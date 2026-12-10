<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Outgoing e-mail (PHPMailer). config.php:
 *   'mail' => [
 *     'transport' => 'smtp',          // smtp | mail (PHP mail()) | log (writes .eml files, for testing)
 *     'host' => 'send.one.com', 'port' => 465, 'secure' => 'ssl', // or 587 + 'tls'
 *     'user' => 'faktura@cass.se', 'pass' => '...',
 *     'from_email' => 'faktura@cass.se', 'from_name' => 'Cass Bookkeeping',
 *   ]
 * The From address is the platform's own (so SPF/DKIM pass); the company's name is shown as sender
 * and replies go to the company's e-mail (Reply-To).
 */
final class MailService
{
    public static function transport(): string
    {
        $t = (string) App::config('mail.transport', '');
        if ($t === '') {
            $t = App::config('mail.host') ? 'smtp' : (App::isDev() ? 'log' : 'none');
        }
        return $t;
    }

    public static function enabled(): bool
    {
        return in_array(self::transport(), ['smtp', 'mail', 'log'], true) && self::fromEmail() !== '';
    }

    public static function fromEmail(): string
    {
        $from = (string) App::config('mail.from_email', App::config('mail.user', ''));
        return $from !== '' ? $from : (App::isDev() ? 'noreply@example.com' : '');
    }

    /**
     * @param string[] $to
     * @param array<array{name:string,content:string,mime:string}> $attachments
     * @return string transport used
     */
    public static function send(array $to, string $subject, string $text, array $attachments = [], string $fromName = '', string $replyTo = '', array $bcc = [], ?string $html = null, array $embedded = []): string
    {
        if (!self::enabled()) {
            throw new \App\Core\ValidationException('inv.error_mail_not_configured');
        }
        $m = new PHPMailer(true);
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->Encoding = 'base64';
        $transport = self::transport();
        if ($transport === 'smtp') {
            $m->isSMTP();
            $m->Host = (string) App::config('mail.host');
            $m->Port = (int) App::config('mail.port', 465);
            $secure = (string) App::config('mail.secure', 'ssl');
            $m->SMTPSecure = $secure === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : ($secure === '' ? '' : PHPMailer::ENCRYPTION_SMTPS);
            $m->SMTPAuth = (string) App::config('mail.user', '') !== '';
            $m->Username = (string) App::config('mail.user', '');
            $m->Password = (string) App::config('mail.pass', '');
            $m->Timeout = 20;
        } else {
            $m->isMail();
        }
        $m->setFrom(self::fromEmail(), $fromName !== '' ? $fromName : (string) App::config('mail.from_name', 'Cass Bookkeeping'));
        foreach ($to as $addr) {
            $m->addAddress($addr);
        }
        foreach ($bcc as $addr) {
            $m->addBCC($addr);
        }
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $m->addReplyTo($replyTo, $fromName);
        }
        $m->Subject = $subject;
        if ($html !== null) {
            $m->isHTML(true);
            $m->Body = $html;
            $m->AltBody = $text;
        } else {
            $m->isHTML(false);
            $m->Body = $text;
        }
        foreach ($embedded as $img) {
            $m->addStringEmbeddedImage($img['content'], $img['cid'], $img['name'], PHPMailer::ENCODING_BASE64, $img['mime']);
        }
        foreach ($attachments as $a) {
            $m->addStringAttachment($a['content'], $a['name'], PHPMailer::ENCODING_BASE64, $a['mime']);
        }
        if ($transport === 'log') {
            $m->preSend();
            $dir = rtrim((string) App::config('storage_path', App::root() . '/storage'), '/') . '/logs/mail';
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            file_put_contents($dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', $m->getSentMIMEMessage());
            return 'log';
        }
        $m->send();
        return $transport;
    }
}
