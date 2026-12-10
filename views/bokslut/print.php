<?php
use App\Services\YearCheckService;
$tn = $ar['tenant'];
$d = $ar['closing']['data'];
$curLabel = YearCheckService::label($year);
$kr = fn (int $ore) => number_format((int) round($ore / 100), 0, ',', "\u{00A0}");
$nl = fn (string $s) => nl2br(e($s));
$dis = $ar['disposition'];
$eq = $ar['equity'];
$note = 0;
?><!DOCTYPE html>
<html lang="sv">
<head>
<meta charset="utf-8">
<title>Årsredovisning <?= e($curLabel) ?> · <?= e($tn['name']) ?></title>
<link rel="stylesheet" href="<?= e(asset('bokslut.css')) ?>">
</head>
<body class="ar-doc">
<div class="ar-toolbar no-print"><button onclick="window.print()">🖨 <?= e(t('common.print')) ?></button> <span><?= e(t('closing.print_hint')) ?></span></div>

<section class="ar-page ar-cover">
  <div class="ar-cover-inner">
    <p class="ar-kicker">Årsredovisning</p>
    <h1><?= e($tn['name']) ?></h1>
    <p class="ar-org">Org.nr <?= e($tn['org_nr']) ?></p>
    <p>för räkenskapsåret<br><strong><?= e($year['start_date']) ?> – <?= e($year['end_date']) ?></strong></p>
    <p class="ar-small">Styrelsen avger följande årsredovisning.</p>
    <table class="ar-toc">
      <tr><td>Förvaltningsberättelse</td><td>2</td></tr>
      <tr><td>Resultaträkning</td><td>3</td></tr>
      <tr><td>Balansräkning</td><td>4</td></tr>
      <tr><td>Noter</td><td>5</td></tr>
    </table>
    <p class="ar-small">Alla belopp redovisas, om inte annat särskilt anges, i svenska kronor (SEK).</p>
  </div>
</section>

<section class="ar-page">
  <h2>Förvaltningsberättelse</h2>
  <h3>Verksamheten</h3>
  <p><strong>Allmänt om verksamheten</strong><br><?= $nl((string) ($d['business_description'] ?? '')) ?: '<em class="ar-missing">' . e(t('closing.missing_text')) . '</em>' ?></p>
  <?php if (($d['registered_office'] ?? $tn['city']) !== ''): ?><p>Företaget har sitt säte i <?= e($d['registered_office'] ?? $tn['city']) ?>.</p><?php endif; ?>
  <?php if (trim((string) ($d['significant_events'] ?? '')) !== ''): ?><p><strong>Väsentliga händelser under räkenskapsåret</strong><br><?= $nl((string) $d['significant_events']) ?></p><?php endif; ?>

  <h3>Flerårsöversikt</h3>
  <table class="ar-table">
    <thead><tr><th></th><?php foreach ($ar['multi'] as $m): ?><th class="right"><?= e($m['label']) ?></th><?php endforeach; ?></tr></thead>
    <tr><td>Nettoomsättning</td><?php foreach ($ar['multi'] as $m): ?><td class="right mono"><?= e($kr($m['net_sales'])) ?></td><?php endforeach; ?></tr>
    <tr><td>Resultat efter finansiella poster</td><?php foreach ($ar['multi'] as $m): ?><td class="right mono"><?= e($kr($m['result_after_financial'])) ?></td><?php endforeach; ?></tr>
    <tr><td>Soliditet (%)</td><?php foreach ($ar['multi'] as $m): ?><td class="right mono"><?= $m['solidity'] !== null ? e(number_format($m['solidity'], 1, ',', '')) : '–' ?></td><?php endforeach; ?></tr>
  </table>

  <h3>Förändringar i eget kapital</h3>
  <table class="ar-table">
    <thead><tr><th></th><th class="right">Aktiekapital</th><th class="right">Balanserat resultat</th><th class="right">Årets resultat</th><th class="right">Totalt</th></tr></thead>
    <?php foreach ([['Belopp vid årets ingång', 'start'], ['Disposition och övriga förändringar', 'change'], ['Årets resultat', 'result'], ['Belopp vid årets utgång', 'end']] as [$lbl, $k]): ?>
      <tr class="<?= $k === 'end' ? 'ar-sum' : '' ?>"><td><?= e($lbl) ?></td><?php foreach ($eq[$k] as $v): ?><td class="right mono"><?= e($kr($v)) ?></td><?php endforeach; ?><td class="right mono"><?= e($kr(array_sum($eq[$k]))) ?></td></tr>
    <?php endforeach; ?>
  </table>

  <h3>Resultatdisposition</h3>
  <p>Styrelsen föreslår att till förfogande stående medel:</p>
  <table class="ar-table ar-narrow">
    <tr><td>Balanserat resultat</td><td class="right mono"><?= e($kr($dis['retained'])) ?></td></tr>
    <tr><td>Årets resultat</td><td class="right mono"><?= e($kr($dis['result'])) ?></td></tr>
    <tr class="ar-sum"><td>Summa</td><td class="right mono"><?= e($kr($dis['total'])) ?></td></tr>
  </table>
  <p>disponeras enligt följande:</p>
  <table class="ar-table ar-narrow">
    <?php if ($dis['dividend']): ?><tr><td>Utdelas till aktieägare</td><td class="right mono"><?= e($kr($dis['dividend'])) ?></td></tr><?php endif; ?>
    <tr><td>Balanseras i ny räkning</td><td class="right mono"><?= e($kr($dis['carried'])) ?></td></tr>
    <tr class="ar-sum"><td>Summa</td><td class="right mono"><?= e($kr($dis['total'])) ?></td></tr>
  </table>
  <p>Företagets resultat och ställning i övrigt framgår av efterföljande resultat- och balansräkning med noter.</p>
</section>

<section class="ar-page">
  <h2>Resultaträkning</h2>
  <?php $which = 'income'; require __DIR__ . '/_statements.php'; ?>
</section>

<section class="ar-page">
  <h2>Balansräkning</h2>
  <?php $which = 'balance'; require __DIR__ . '/_statements.php'; ?>
</section>

<section class="ar-page">
  <h2>Noter</h2>
  <h3>Not <?= ++$note ?> Redovisningsprinciper</h3>
  <p><?= $nl((string) ($d['accounting_principles'] ?? '')) ?></p>
  <h3>Not <?= ++$note ?> Medelantalet anställda</h3>
  <table class="ar-table ar-narrow"><tr><td>Medelantalet anställda</td><td class="right mono"><?= e(($d['employees'] ?? '') !== '' ? $d['employees'] : '0') ?></td></tr></table>
  <?php if (trim((string) ($d['extra_notes'] ?? '')) !== ''): ?>
    <h3>Not <?= ++$note ?> Övriga upplysningar</h3>
    <p><?= $nl((string) $d['extra_notes']) ?></p>
  <?php endif; ?>

  <h3 class="ar-sign-head">Underskrifter</h3>
  <p><?= e(($d['signing_place'] ?? '') ?: ($tn['city'] ?: '__________')) ?>, <?= e(($d['signing_date'] ?? '') ?: '____-__-__') ?></p>
  <div class="ar-signs">
    <?php foreach ($ar['board'] ?: ['', ''] as $b): $parts = array_map('trim', explode(',', $b, 2)); ?>
      <div class="ar-sign"><div class="ar-sign-line"></div><div><?= e($parts[0]) ?></div><div class="ar-small"><?= e($parts[1] ?? '') ?></div></div>
    <?php endforeach; ?>
  </div>
</section>
</body>
</html>
