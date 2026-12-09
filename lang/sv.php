<?php
// Svenska
$t = [
    // Navigation
    'nav.bookkeeping' => 'Bokföring', 'nav.dashboard' => 'Översikt', 'nav.vouchers' => 'Verifikationer', 'nav.accounts' => 'Kontoplan',
    'nav.years' => 'Räkenskapsår', 'nav.reports' => 'Rapporter', 'nav.vat' => 'Momsrapport', 'nav.reports_all' => 'Alla rapporter',
    'nav.sie' => 'SIE import/export', 'nav.company' => 'Företag', 'nav.company_info' => 'Företagsuppgifter', 'nav.members' => 'Användare',
    'nav.audit' => 'Behandlingshistorik', 'nav.admin' => 'Superadmin', 'nav.switch_company' => 'Byt företag', 'nav.api' => 'API-nycklar',

    // Common
    'common.save' => 'Spara', 'common.saved' => 'Sparat.', 'common.cancel' => 'Avbryt', 'common.edit' => 'Ändra', 'common.remove' => 'Ta bort',
    'common.email' => 'E-post', 'common.name' => 'Namn', 'common.date' => 'Datum', 'common.description' => 'Beskrivning', 'common.amount' => 'Belopp',
    'common.from' => 'Från', 'common.to' => 'Till', 'common.all' => 'Alla', 'common.filter' => 'Filtrera…', 'common.show_all' => 'Visa alla',
    'common.print' => 'Skriv ut / PDF', 'common.update' => 'Uppdatera', 'common.back_home' => 'Till översikten', 'common.newer' => 'Nyare',
    'common.older' => 'Äldre', 'common.coming' => 'Kommer snart', 'common.copy' => 'Kopiera',

    // Auth
    'auth.tagline' => 'Bokföring för svenska företag', 'auth.welcome' => 'Välkommen', 'auth.intro' => 'Logga in för att fortsätta till din bokföring.',
    'auth.login' => 'Logga in', 'auth.signup' => 'Skapa konto', 'auth.logout' => 'Logga ut', 'auth.dev_login' => 'Logga in (utvecklingsläge)',
    'auth.not_configured' => 'Inloggning är inte konfigurerad. Fyll i Auth0-uppgifterna i config.php.',
    'auth.failed' => 'Inloggningen misslyckades. {detail}', 'auth.verify_email' => 'Bekräfta din e-postadress via länken vi skickade och logga sedan in igen.',

    // Roles & legal forms
    'role.owner' => 'Ägare', 'role.bookkeeper' => 'Bokförare', 'role.readonly' => 'Läsbehörighet',
    'role.owner_desc' => 'allt, inklusive användare och låsning', 'role.bookkeeper_desc' => 'bokföra och rapporter', 'role.readonly_desc' => 't.ex. revisor',
    'legal.AB' => 'Aktiebolag', 'legal.EF' => 'Enskild firma', 'legal.HB' => 'Handelsbolag', 'legal.KB' => 'Kommanditbolag',
    'legal.EK' => 'Ekonomisk förening', 'legal.IF' => 'Ideell förening', 'legal.OTHER' => 'Annan',

    // Dashboard
    'dashboard.hello' => 'Hej {name}!', 'dashboard.subtitle' => '{company} · räkenskapsår {from} – {to}',
    'dashboard.revenue' => 'Intäkter', 'dashboard.expenses' => 'Kostnader', 'dashboard.result' => 'Resultat', 'dashboard.cash' => 'Likvida medel',
    'dashboard.cash_sub' => 'Kassa och bank (19xx)', 'dashboard.vat_period' => 'Moms innevarande period', 'dashboard.this_year' => 'Hittills i år',
    'dashboard.monthly' => 'Intäkter och kostnader per månad', 'dashboard.no_data' => 'Inga bokförda verifikationer ännu.',
    'dashboard.recent' => 'Senaste verifikationer', 'dashboard.quick_vat' => 'Momsdeklarationens rutor', 'dashboard.quick_tb' => 'Saldon per konto',
    'dashboard.quick_sie' => 'Flytta data till/från andra system', 'dashboard.quick_years' => '{count} bokförda verifikationer i år',

    // Company
    'company.choose' => 'Välj företag', 'company.choose_sub' => 'Företag du har tillgång till.', 'company.new' => 'Nytt företag',
    'company.none_title' => 'Inget företag ännu', 'company.none_text' => 'Lägg upp ditt första företag för att börja bokföra.',
    'company.created' => 'Företaget är skapat med BAS-kontoplan och ett första räkenskapsår.', 'company.create' => 'Skapa företag',
    'company.form_sub' => 'Uppgifterna används i rapporter, SIE-filer och kommande deklarationer till Skatteverket.',
    'company.basics' => 'Grunduppgifter', 'company.name' => 'Företagsnamn', 'company.org_nr' => 'Organisationsnummer', 'company.legal_form' => 'Bolagsform',
    'company.sni' => 'SNI-kod', 'company.contact' => 'Kontaktperson', 'company.address' => 'Adress och kontakt', 'company.address1' => 'Gatuadress',
    'company.address2' => 'Adressrad 2', 'company.postal_code' => 'Postnummer', 'company.city' => 'Ort', 'company.country' => 'Land',
    'company.phone' => 'Telefon', 'company.website' => 'Webbplats', 'company.tax' => 'Moms och redovisning', 'company.f_skatt' => 'Godkänd för F-skatt',
    'company.vat_registered' => 'Momsregistrerad', 'company.vat_number' => 'Momsregistreringsnummer', 'company.vat_number_auto' => 'Skapas automatiskt (SE…01)',
    'company.vat_period' => 'Momsredovisningsperiod', 'company.method' => 'Bokföringsmetod', 'company.method_invoice' => 'Faktureringsmetoden',
    'company.method_cash' => 'Kontantmetoden', 'company.standard' => 'Regelverk', 'company.fy_start' => 'Räkenskapsåret börjar',
    'company.first_year' => 'Första räkenskapsår (startår)', 'company.payment' => 'Betalningsuppgifter',

    // Members
    'members.sub' => 'Vilka som har tillgång till företagets bokföring.', 'members.role' => 'Roll', 'members.last_login' => 'Senast inloggad',
    'members.pending' => 'Inbjuden', 'members.invite' => 'Bjud in', 'members.invite_sub' => 'Personen får tillgång när hen loggar in med denna e-postadress.',
    'members.send_invite' => 'Lägg till', 'members.invited' => 'Inbjudan är registrerad.', 'members.removed' => 'Användaren är borttagen.',
    'members.confirm_remove' => 'Ta bort användarens åtkomst till företaget?',

    // Audit
    'audit.sub' => 'Alla ändringar i bokföringen loggas (vem, när och vad) enligt bokföringslagen.', 'audit.time' => 'Tid', 'audit.user' => 'Användare',
    'audit.what' => 'Händelse', 'audit.details' => 'Detaljer', 'audit.show' => 'Visa ändring',
    'audit.action.created' => 'Skapad', 'audit.action.updated' => 'Ändrad', 'audit.action.draft_created' => 'Utkast skapat', 'audit.action.posted' => 'Bokförd',
    'audit.action.posted_changed' => 'Bokförd verifikation ändrad', 'audit.action.reversed' => 'Rättad med motverifikation', 'audit.action.draft_deleted' => 'Utkast borttaget',
    'audit.action.attachment_added' => 'Bilaga tillagd', 'audit.action.attachment_removed' => 'Bilaga borttagen',
    'audit.action.opening_balances_carried_over' => 'Ingående balanser överförda', 'audit.action.opening_balances_set' => 'Ingående balanser ändrade',
    'audit.action.locked' => 'Period låst', 'audit.action.closed' => 'Räkenskapsår stängt', 'audit.action.invited' => 'Användare inbjuden',
    'audit.action.role_changed' => 'Roll ändrad', 'audit.action.removed' => 'Borttagen', 'audit.action.settled' => 'Momsredovisning bokförd',
    'audit.action.imported' => 'SIE importerad', 'audit.action.exported' => 'SIE exporterad', 'audit.action.status_active' => 'Aktiverat',
    'audit.action.status_suspended' => 'Spärrat', 'audit.action.super_admin_entered' => 'Superadmin öppnade företaget',
    'audit.action.super_admin_toggled' => 'Superadmin-behörighet ändrad', 'audit.action.active_toggled' => 'Konto aktiverat/inaktiverat',
    'audit.action.migrated' => 'Databas uppdaterad', 'audit.action.revoked' => 'Återkallad',

    // Years
    'years.fiscal_year' => 'Räkenskapsår', 'years.sub' => 'Räkenskapsår, ingående balanser och periodlåsning.', 'years.create_next' => 'Skapa nästa år',
    'years.vouchers' => 'bokförda verifikationer', 'years.drafts' => 'utkast', 'years.status_open' => 'Öppet', 'years.status_closed' => 'Stängt',
    'years.locked_through' => 'Låst t.o.m. {date}', 'years.opening_balances' => 'Ingående balanser', 'years.carry_over' => 'Hämta IB från föregående år',
    'years.lock' => 'Lås t.o.m.', 'years.close' => 'Stäng året', 'years.custom' => 'Avvikande eller förlängt räkenskapsår',
    'years.custom_sub' => 'Ett räkenskapsår är normalt 12 månader men får vara kortare eller upp till 18 månader vid start eller omläggning.',
    'years.create' => 'Skapa räkenskapsår', 'years.created' => 'Räkenskapsåret är skapat.', 'years.locked' => 'Perioden är låst.',
    'years.closed' => 'Räkenskapsåret är stängt.', 'years.carried_over' => '{count} ingående balanser hämtades från föregående år.',
    'years.confirm_carry' => 'Ersätt årets ingående balanser med föregående års utgående balanser?',
    'years.confirm_lock' => 'Låsta perioder kan inte ändras eller låsas upp. Fortsätta?',
    'years.confirm_close' => 'Stäng räkenskapsåret? Inga fler ändringar kan göras.',
    'years.opening_sub' => 'Balanskontonas saldon vid årets början.', 'years.only_nonzero' => 'Visa bara konton med saldo',
    'years.ib_amount' => 'Ingående balans', 'years.ib_sum' => 'Summa (ska vara 0)',
    'years.ib_help' => 'Tillgångar anges positivt (debet) och skulder/eget kapital negativt (kredit). Summan måste bli noll.',

    // Accounts
    'accounts.sub' => 'Företagets kontoplan baserad på BAS. Kopplingen till momsdeklarationens rutor styr momsrapporten.',
    'accounts.import_bas' => 'Komplettera med BAS', 'accounts.new' => 'Nytt konto', 'accounts.search' => 'Sök kontonummer eller namn…',
    'accounts.number' => 'Konto', 'accounts.name' => 'Kontonamn', 'accounts.name_sv' => 'Namn (svenska)', 'accounts.name_en' => 'Namn (engelska)',
    'accounts.vat_box' => 'Momsruta', 'accounts.class' => 'Kontoklass', 'accounts.account' => 'Konto', 'accounts.sru' => 'SRU-kod',
    'accounts.active' => 'Aktivt', 'accounts.imported' => '{count} konton lades till från BAS.',
    'accounts.class_1' => 'Tillgångar', 'accounts.class_2' => 'Eget kapital och skulder', 'accounts.class_3' => 'Rörelsens inkomster',
    'accounts.class_4' => 'Material och varor', 'accounts.class_5' => 'Övriga externa kostnader', 'accounts.class_6' => 'Övriga externa kostnader',
    'accounts.class_7' => 'Personal och avskrivningar', 'accounts.class_8' => 'Finansiella poster och resultat',

    // Vouchers
    'vouchers.new' => 'Ny verifikation', 'vouchers.drafts' => 'Utkast', 'vouchers.posted' => 'Bokförda', 'vouchers.status_draft' => 'Utkast',
    'vouchers.status_posted' => 'Bokförd', 'vouchers.untitled' => '(utan beskrivning)', 'vouchers.none' => 'Inga verifikationer ännu.',
    'vouchers.search' => 'Sök text, nummer (A12) eller konto…', 'vouchers.number' => 'Nr', 'vouchers.series' => 'Serie',
    'vouchers.account' => 'Konto', 'vouchers.row_text' => 'Radtext', 'vouchers.debit' => 'Debet', 'vouchers.credit' => 'Kredit',
    'vouchers.total' => 'Summa', 'vouchers.difference' => 'Differens', 'vouchers.description_ph' => 'T.ex. Inköp kontorsmaterial, Clas Ohlson',
    'vouchers.post' => 'Bokför', 'vouchers.posted_flash' => 'Verifikation {number} är bokförd.', 'vouchers.copy' => 'Kopiera', 'vouchers.delete_draft' => 'Ta bort utkast',
    'vouchers.reverse' => 'Rätta (motverifikation)', 'vouchers.save_and_new' => 'Ny verifikation', 'vouchers.attachments' => 'Underlag',
    'vouchers.drop_here' => 'Släpp kvitton här eller klicka', 'vouchers.history' => 'Historik', 'vouchers.locked' => 'Låst period',
    'vouchers.is_reversal_of' => 'Denna verifikation rättar', 'vouchers.was_reversed_by' => 'Denna verifikation är rättad av',
    'vouchers.reversed' => 'Rättad', 'vouchers.confirm_delete' => 'Ta bort utkastet?',
    'vouchers.confirm_reverse' => 'Skapa en motverifikation som nollställer denna?', 'vouchers.deleted' => 'Utkastet är borttaget.',
    'vouchers.reversed_flash' => 'Motverifikation skapad.', 'vouchers.posted' => 'Bokförda',
    'vouchers.source_api' => 'API', 'vouchers.source_sie_import' => 'SIE', 'vouchers.source_vat_settlement' => 'Moms', 'vouchers.source_reversal' => 'Rättelse',

    // Editor (JS)
    'editor.saving' => 'Sparar…', 'editor.saved' => 'Sparat', 'editor.save_failed' => 'Kunde inte spara', 'editor.not_saved_unbalanced' => 'Ej sparat – verifikationen måste balansera',
    'editor.offline' => 'Ingen anslutning – försöker igen', 'editor.conflict' => 'Verifikationen ändrades i ett annat fönster. Ladda om sidan.',
    'editor.post_confirm' => 'Bokför verifikationen? Den får ett löpnummer.', 'editor.posted_ok' => 'Bokförd som', 'editor.unknown_account' => 'Okänt konto',
    'editor.upload_failed' => 'Uppladdningen misslyckades', 'editor.remove_attachment' => 'Ta bort bilagan?', 'editor.type_to_search' => 'Kontonummer eller namn',
    'editor.no_match' => 'Inget konto matchar', 'editor.draft_autosave' => 'Sparas automatiskt', 'editor.readonly' => 'Skrivskyddad',
    'editor.posted_autosave' => 'Bokförd verifikation: ändringar sparas automatiskt när den balanserar och loggas i historiken.',
    'editor.balance' => 'Balansera', 'editor.balance_hint' => 'Lägg differensen på sista raden',

    // Reports
    'report.trial_balance' => 'Saldobalans', 'report.trial_balance_desc' => 'Ingående balans, periodens rörelser och utgående balans per konto.',
    'report.ledger' => 'Huvudbok', 'report.ledger_desc' => 'Alla transaktioner per konto med löpande saldo.',
    'report.journal' => 'Grundbok', 'report.journal_desc' => 'Verifikationer i registreringsordning.',
    'report.unbooked_prior' => 'Ej överfört resultat tidigare år', 'report.unbooked_prior_note' => 'Ingående balanser summerar inte till noll ({diff}). Det brukar vara ett tidigare års resultat som inte bokats mot eget kapital. Det visas som en egen rad under eget kapital, och en bokslutsverifikation rättar det.', 'report.raw_signs' => 'Fortnox-tecken', 'report.raw_signs_hint' => 'Visar saldon som i bokföringen: debet plus, kredit minus (som Fortnox balansrapport).',
    'report.compare' => 'Jämför med',
    'report.income' => 'Resultaträkning', 'report.income_desc' => 'Intäkter och kostnader för perioden.',
    'report.balance' => 'Balansräkning', 'report.balance_desc' => 'Tillgångar, eget kapital och skulder per datum.',
    'report.vat_desc' => 'Momsdeklarationens rutor per period.', 'report.opening' => 'Ingående', 'report.closing' => 'Utgående',
    'report.balance_col' => 'Saldo', 'report.accounts' => 'Konton', 'report.no_data' => 'Inga transaktioner för vald period.',
    'report.printed' => 'Utskriven', 'report.registered' => 'reg.', 'report.as_of' => 'per', 'report.unclosed_result' => 'Beräknat resultat',
    'report.operating_result' => 'Rörelseresultat', 'report.result_after_financial' => 'Resultat efter finansiella poster', 'report.net_result' => 'Årets resultat',
    'report.side_assets' => 'Tillgångar', 'report.side_liabilities' => 'Eget kapital och skulder',
    'report.total_assets' => 'Summa tillgångar', 'report.total_liabilities' => 'Summa eget kapital och skulder',
    'report.balance_mismatch' => 'Balansräkningen balanserar inte (differens {diff}). Kontrollera ingående balanser.',
    'report.g.net_sales' => 'Nettoomsättning', 'report.g.other_operating_income' => 'Övriga rörelseintäkter', 'report.g.goods' => 'Råvaror och förnödenheter / handelsvaror',
    'report.g.other_external' => 'Övriga externa kostnader', 'report.g.personnel' => 'Personalkostnader', 'report.g.depreciation' => 'Avskrivningar',
    'report.g.other_operating_expenses' => 'Övriga rörelsekostnader', 'report.g.financial' => 'Finansiella poster', 'report.g.appropriations' => 'Bokslutsdispositioner',
    'report.g.tax' => 'Skatt', 'report.g.fixed_assets' => 'Anläggningstillgångar', 'report.g.current_assets' => 'Omsättningstillgångar',
    'report.g.equity' => 'Eget kapital', 'report.g.untaxed_reserves' => 'Obeskattade reserver', 'report.g.provisions' => 'Avsättningar',
    'report.g.long_term_liabilities' => 'Långfristiga skulder', 'report.g.short_term_liabilities' => 'Kortfristiga skulder',

    // VAT
    'vat.title' => 'Momsdeklaration', 'vat.sub' => 'Underlag till momsdeklarationen. Redovisningsperiod: {period}.', 'vat.box' => 'Ruta',
    'vat.to_pay' => 'att betala', 'vat.to_receive' => 'att få tillbaka', 'vat.period' => 'Period', 'vat.due' => 'Sista dag',
    'vat.period_month' => 'Månad', 'vat.period_quarter' => 'Kvartal', 'vat.period_year' => 'Helår', 'vat.quarter_short' => 'Kv',
    'vat.settlement' => 'Momsredovisning', 'vat.settlement_desc' => 'Bokför avräkningen: momskontona nollas mot 2650 och öresavrundning mot 3740.',
    'vat.lock_period' => 'Lås perioden efter bokföring', 'vat.create_settlement' => 'Bokför momsredovisning', 'vat.settled' => 'Momsredovisningen är bokförd.',
    'vat.already_settled' => 'Perioden är redan redovisad.', 'vat.show_settlement' => 'Visa verifikationen', 'vat.confirm_settle' => 'Bokför momsredovisningen för perioden?',
    'vat.skv_export_soon' => 'Export av momsdeklaration till Skatteverket (fil för e-tjänsten).', 'vat.accounts' => 'Konton i underlaget',
    'vat.no_transactions' => 'Inga momstransaktioner i perioden.', 'vat.history' => 'Tidigare redovisningar',
    'vat.section_A' => 'Momspliktig försäljning eller uttag exkl. moms', 'vat.section_B' => 'Utgående moms på försäljning eller uttag i ruta 05–08',
    'vat.section_C' => 'Momspliktiga inköp vid omvänd skattskyldighet', 'vat.section_D' => 'Utgående moms på inköp i ruta 20–24',
    'vat.section_E' => 'Försäljning m.m. som är undantagen från moms', 'vat.section_F' => 'Ingående moms', 'vat.section_G' => 'Moms att betala eller få tillbaka',
    'vat.section_H' => 'Import', 'vat.section_I' => 'Utgående moms på import i ruta 50',
    'vat.box_05' => 'Momspliktig försäljning som inte ingår i annan ruta nedan', 'vat.box_06' => 'Momspliktiga uttag', 'vat.box_07' => 'Beskattningsunderlag vid vinstmarginalbeskattning',
    'vat.box_08' => 'Hyresinkomster vid frivillig skattskyldighet', 'vat.box_10' => 'Utgående moms 25 %', 'vat.box_11' => 'Utgående moms 12 %', 'vat.box_12' => 'Utgående moms 6 %',
    'vat.box_20' => 'Inköp av varor från ett annat EU-land', 'vat.box_21' => 'Inköp av tjänster från ett annat EU-land enligt huvudregeln',
    'vat.box_22' => 'Inköp av tjänster från ett land utanför EU', 'vat.box_23' => 'Inköp av varor i Sverige som köparen är skattskyldig för',
    'vat.box_24' => 'Övriga inköp av tjänster', 'vat.box_30' => 'Utgående moms 25 %', 'vat.box_31' => 'Utgående moms 12 %', 'vat.box_32' => 'Utgående moms 6 %',
    'vat.box_35' => 'Försäljning av varor till ett annat EU-land', 'vat.box_36' => 'Försäljning av varor utanför EU',
    'vat.box_37' => 'Mellanmans inköp av varor vid trepartshandel', 'vat.box_38' => 'Mellanmans försäljning av varor vid trepartshandel',
    'vat.box_39' => 'Försäljning av tjänster till näringsidkare i annat EU-land enligt huvudregeln', 'vat.box_40' => 'Övrig försäljning av tjänster omsatta utanför Sverige',
    'vat.box_41' => 'Försäljning när köparen är skattskyldig i Sverige', 'vat.box_42' => 'Övrig försäljning m.m.', 'vat.box_48' => 'Ingående moms att dra av',
    'vat.box_49' => 'Moms att betala eller få tillbaka', 'vat.box_50' => 'Beskattningsunderlag vid import',
    'vat.box_60' => 'Utgående moms 25 %', 'vat.box_61' => 'Utgående moms 12 %', 'vat.box_62' => 'Utgående moms 6 %',

    // SIE
    'sie.sub' => 'SIE4 är standardformatet för att flytta bokföring mellan system och till revisorn.', 'sie.export' => 'Exportera SIE4',
    'sie.export_desc' => 'Hela räkenskapsåret {from} – {to}: kontoplan, balanser och alla bokförda verifikationer.', 'sie.download' => 'Ladda ner SIE-fil',
    'sie.preview_btn' => 'Läs in och förhandsgranska', 'sie.preview_title' => 'Kontrollera importen', 'sie.preview_sub' => 'Inget är bokfört än. Kontrollera sammanställningen och bekräfta.', 'sie.cannot_import' => 'Filen kan inte importeras', 'sie.check_this' => 'Bra att veta', 'sie.and_more' => '…och {count} till', 'sie.from_file' => 'I filen', 'sie.file' => 'Fil', 'sie.company' => 'Företag', 'sie.program' => 'Exporterad från', 'sie.year' => 'Räkenskapsår', 'sie.year_exists' => 'befintligt år', 'sie.year_new' => 'skapas', 'sie.will_import' => 'Importeras', 'sie.vouchers' => 'Verifikationer', 'sie.of_in_file' => 'av {count} i filen', 'sie.series' => 'Serier', 'sie.turnover' => 'Summa debet', 'sie.opening_balances' => 'Ingående balanser', 'sie.accounts_lc' => 'konton', 'sie.assets' => 'tillgångar', 'sie.accounts' => 'Kontoplan', 'sie.new_accounts' => '{count} nya för företaget', 'sie.result' => 'Årets resultat', 'sie.ub_check' => 'Utgående balanser', 'sie.ub_ok' => 'stämmer med filen ({count} konton)', 'sie.ub_bad' => '{count} konton skiljer sig från filen', 'sie.skipped_title' => 'Hoppas över', 'sie.skipped_sub' => 'De här har bara nollbelopp (t.ex. en faktura på 0 kr i Fortnox), så det finns inget att bokföra.', 'sie.cancel' => 'Avbryt', 'sie.confirm_btn' => 'Importera {count} verifikationer', 'sie.cancelled' => 'Importen avbröts. Inget bokfördes.', 'sie.preview_expired' => 'Förhandsgranskningen har gått ut. Välj filen igen.', 'sie.imported' => 'Importerat {year}: {vouchers} verifikationer, {opening_balances} ingående balanser.', 'sie.w_orgnr' => 'Org.nr i filen ({file}) skiljer sig från företagets ({company}).', 'sie.w_ib_unbalanced' => 'Ingående balanser i filen summerar inte till noll (differens {diff}). Det brukar betyda att föregående år inte är avslutat i det gamla systemet. Balansräkningen visar samma differens tills det rättas.', 'sie.w_skipped_zero' => '{count} verifikationer har bara nollbelopp och hoppas över: {list}.', 'sie.w_zero_rows' => '{count} rader på 0 kr tas inte med.', 'sie.w_ub_mismatch' => 'Beräknade utgående balanser skiljer sig från filen för: {list}.', 'sie.e_year_closed' => 'Räkenskapsåret är stängt.', 'sie.e_year_locked' => 'Räkenskapsåret är låst till och med {date}.', 'sie.e_unbalanced' => '{ver} balanserar inte (differens {diff}).', 'sie.e_date_outside' => '{ver} är daterad {date}, utanför räkenskapsåret.', 'sie.e_bad_account' => '{ver} använder ett ogiltigt konto ({account}).', 'sie.e_duplicate_number' => '{ver} finns två gånger i filen.', 'sie.e_nothing' => 'Filen innehåller inga verifikationer eller ingående balanser.',
    'tour.help' => 'Hjälp', 'tour.replay' => 'Visa guiden för sidan', 'welcome.show' => 'Visa välkomstsidan',
    'tour.next' => 'Nästa', 'tour.back' => 'Tillbaka', 'tour.skip' => 'Hoppa över',
    'tour.done' => 'Klar', 'welcome.title' => 'Välkommen till Cass Bookkeeping', 'welcome.lead' => 'Enkel svensk bokföring. Det här kan du göra:',
    'welcome.vouchers.t' => 'Verifikationer som sparar sig själva', 'welcome.vouchers.d' => 'Bokför med BAS-kontoplanen. Allt sparas medan du skriver.', 'welcome.ai.t' => 'AI läser kvitton',
    'welcome.ai.d' => 'Ladda upp eller fotografera ett kvitto och få ett förslag på verifikation.', 'welcome.vat.t' => 'Momsrapport', 'welcome.vat.d' => 'Momsdeklarationens rutor fylls i per period. Skriv ut eller spara som PDF.',
    'welcome.reports.t' => 'Rapporter', 'welcome.reports.d' => 'Resultaträkning, balansräkning, huvudbok och mer.', 'welcome.sie.t' => 'SIE-import och export',
    'welcome.sie.d' => 'Flytta bokföring från Fortnox eller Visma, eller skicka till revisorn.', 'welcome.api.t' => 'Koppla dina system', 'welcome.api.d' => 'Bokningssajter och butiker kan skicka in verifikationer automatiskt.',
    'welcome.companies.t' => 'Flera företag', 'welcome.companies.d' => 'Byt företag och räkenskapsår längst upp. Bjud in kollegor.', 'welcome.test.t' => 'Testföretag',
    'welcome.test.d' => 'Prova fritt i ett företag som kan raderas.', 'welcome.dont_show' => 'Visa inte igen', 'welcome.tour' => 'Visa mig runt',
    'welcome.start' => 'Kom igång', 'tour.company.t' => 'Företag och räkenskapsår', 'tour.company.d' => 'Byt mellan dina företag här och välj räkenskapsår bredvid.',
    'tour.new_voucher.t' => 'Ny verifikation', 'tour.new_voucher.d' => 'Starta en ny verifikation från vilken sida som helst.', 'tour.kpis.t' => 'Året i korthet',
    'tour.kpis.d' => 'Intäkter, resultat, kassa och moms för perioden, uppdateras när du bokför.', 'tour.help.t' => 'Hjälpen finns alltid här', 'tour.help.d' => 'Klicka på ? för att se guiden för sidan du är på igen.',
    'tour.filter.t' => 'Hitta verifikationer', 'tour.filter.d' => 'Sök på text, nummer (t.ex. A12) eller konto, och visa bara utkast eller bokförda.', 'tour.sort.t' => 'Sortera',
    'tour.sort.d' => 'Klicka på en kolumnrubrik för att sortera. Klicka igen för omvänd ordning.', 'tour.open_row.t' => 'Öppna en verifikation', 'tour.open_row.d' => 'Klicka på en rad för att öppna den. Bläddra sedan med Föregående/Nästa eller piltangenterna.',
    'tour.receipt.t' => 'Börja med kvittot', 'tour.receipt.d' => 'Släpp ett kvitto här eller ta ett foto. AI läser det och fyller i verifikationen åt dig att granska.', 'tour.rows.t' => 'Rader',
    'tour.rows.d' => 'Skriv kontonummer eller namn. Momsrader läggs till automatiskt för konton med moms.', 'tour.ask_ai.t' => 'Fråga AI', 'tour.ask_ai.d' => 'Skriv med egna ord, t.ex. "Betalt med mitt privata kort", så justeras verifikationen.',
    'tour.post.t' => 'Bokför', 'tour.post.d' => 'Allt sparas automatiskt som utkast. Bokför när verifikationen balanserar.', 'tour.vat_period.t' => 'Välj period',
    'tour.vat_period.d' => 'Välj månad, kvartal eller år att redovisa.', 'tour.vat_sum.t' => 'Att betala eller få tillbaka', 'tour.vat_sum.d' => 'Resultatet för ruta 49, med momsdeklarationens alla rutor nedanför.',
    'tour.vat_print.t' => 'Skriv ut eller PDF', 'tour.vat_print.d' => 'Skriv ut rapporten eller spara den som PDF.', 'tour.reports.t' => 'Alla rapporter',
    'tour.reports.d' => 'Resultaträkning, balansräkning, råbalans, huvudbok och grundbok för valfri period.', 'tour.acc_search.t' => 'Sök konto', 'tour.acc_search.d' => 'Hitta ett konto på nummer eller namn.',
    'tour.acc_new.t' => 'Nytt konto', 'tour.acc_new.d' => 'Lägg till ett eget konto med momsruta och momssats.', 'tour.sie_export.t' => 'Exportera',
    'tour.sie_export.d' => 'Ladda ner hela året som SIE4-fil till revisorn.', 'tour.sie_import.t' => 'Importera', 'tour.sie_import.d' => 'Hämta in ett år från Fortnox eller Visma. Du ser en sammanställning innan något bokförs.',
    'tour.api_create.t' => 'Skapa API-nyckel', 'tour.api_create.d' => 'En nyckel per system, t.ex. din bokningssajt.', 'tour.api_steps.t' => 'Så fungerar det',
    'tour.api_steps.d' => 'Följ stegen och exemplet för att skicka in verifikationer automatiskt.', 'tour.years.t' => 'Räkenskapsår', 'tour.years.d' => 'Skapa nästa år, ange ingående balanser, lås perioder och stäng året.',
    'tour.members.t' => 'Bjud in', 'tour.members.d' => 'Ge revisorn eller en kollega åtkomst som ägare, bokförare eller läsbehörig.',
    'sie.details' => 'Detaljerad vy', 'sie.details_sub' => 'Fel, det som hoppas över och alla verifikationer', 'sie.d_errors' => 'Fel', 'sie.d_skipped' => 'Verifikationer som hoppas över (0 kr)', 'sie.d_zero_rows' => 'Rader som inte tas med (0 kr)', 'sie.d_zero_rows_sub' => 'Raderna är på 0 kr. Resten av verifikationen importeras som vanligt.', 'sie.d_none' => 'Inga.', 'sie.d_vouchers' => 'Verifikationer som importeras', 'sie.d_series' => '{count} verifikationer', 'sie.d_rows' => 'Rader', 'sie.d_show' => 'Visa lista', 'sie.d_sum' => 'Summa', 'sie.d_new_accounts' => 'Nya konton för företaget',
    'sie.import' => 'Importera SIE4', 'sie.import_desc' => 'Läser in ett räkenskapsår (#RAR 0) från t.ex. Fortnox eller Visma. Året måste sakna verifikationer.',
    'sie.import_btn' => 'Importera', 'sie.owner_only' => 'Endast ägare kan importera.', 'sie.confirm_import' => 'Importera filen till detta företag?',

    // API
    'api.title' => 'API-nycklar', 'api.sub' => 'Låt andra system (t.ex. dina bokningssajter) skicka in verifikationer automatiskt.',
    'api.new_key' => 'Din nya API-nyckel', 'api.copy_now' => 'Kopiera nyckeln nu. Den visas bara en gång.', 'api.keys' => 'Nycklar',
    'api.none' => 'Inga API-nycklar ännu.', 'api.key' => 'Nyckel', 'api.access' => 'Behörighet', 'api.last_used' => 'Senast använd',
    'api.read_write' => 'Läsa och bokföra', 'api.read_only' => 'Endast läsa', 'api.revoke' => 'Återkalla', 'api.revoked_badge' => 'Återkallad',
    'api.revoked' => 'Nyckeln är återkallad.', 'api.confirm_revoke' => 'Återkalla nyckeln? System som använder den slutar fungera.',
    'api.create' => 'Skapa nyckel', 'api.name_ph' => 'T.ex. Bokningssajten', 'api.allow_post' => 'Får skapa verifikationer', 'api.create_btn' => 'Skapa API-nyckel',
    'api.name_required' => 'Ange ett namn för nyckeln.', 'api.docs' => 'Så här använder du API:et', 'api.step1' => 'Skapa en nyckel ovan (en per system, t.ex. "Bokningssajt"). Kopiera den, den visas bara en gång.', 'api.step2' => 'Lägg nyckeln i bokningssystemets inställningar, aldrig i kod som körs i webbläsaren.', 'api.step3' => 'När en bokning är betald skickar bokningssystemet ett POST /api/v1/vouchers med bokningsnumret som external_id. Verifikationen syns här direkt.', 'api.step4' => 'Börja med "post": false så skapas utkast du kan granska, byt till true när konteringen ser rätt ut.',
    'api.docs_sub' => 'Skicka JSON med en Bearer-nyckel. Belopp anges i kronor. Konton måste finnas i kontoplanen.',
    'api.docs_notes' => 'Sätt "post": false för att skapa ett utkast som granskas innan bokföring. Ett återförsök med samma source och external_id bokförs aldrig två gånger.',

    // Admin
    'admin.title' => 'Superadmin', 'admin.sub' => 'Alla företag och användare på plattformen.', 'admin.companies' => 'Företag', 'admin.users' => 'Användare',
    'admin.vouchers' => 'Verifikationer', 'admin.storage' => 'Lagring', 'admin.active' => 'aktiva', 'admin.logins_7d' => 'inloggade senaste 7 dagarna',
    'admin.last_30d' => 'senaste 30 dagarna', 'admin.members' => 'Användare', 'admin.last_activity' => 'Senaste aktivitet', 'admin.status' => 'Status',
    'admin.suspended' => 'Spärrat', 'admin.enter' => 'Öppna', 'admin.suspend' => 'Spärra', 'admin.activate' => 'Aktivera',
    'admin.confirm_status' => 'Ändra företagets status?', 'admin.super' => 'Superadmin', 'admin.make_super' => 'Gör till superadmin',
    'admin.revoke_super' => 'Ta bort superadmin', 'admin.disable' => 'Inaktivera', 'admin.enable' => 'Aktivera', 'admin.confirm_admin' => 'Ändra superadmin-behörighet?',
    'admin.activity' => 'Senaste händelser', 'admin.owner_email' => 'Ägarens e-post', 'admin.owner_email_ph' => 'Tomt = du blir ägare',
    'admin.pending_migrations' => 'Databasen behöver uppdateras: {list}', 'admin.migrate' => 'Uppdatera databasen', 'admin.migrated' => '{count} uppdateringar kördes.',
    'admin.auth0_missing' => 'Auth0 är inte konfigurerat. Endast utvecklingsinloggning fungerar.', 'admin.cannot_change_self' => 'Du kan inte ändra ditt eget konto här.',

    // HTTP
    'http.401' => 'Du behöver logga in', 'http.403' => 'Du saknar behörighet', 'http.404' => 'Sidan finns inte', 'http.405' => 'Metoden stöds inte',
    'http.409' => 'Välj ett företag först', 'http.419' => 'Sidan har gått ut. Ladda om och försök igen.', 'http.500' => 'Något gick fel',

    // Errors
    'error.invalid_amount' => 'Ogiltigt belopp: {value}', 'error.invalid_date' => 'Ogiltigt datum.', 'error.invalid_series' => 'Okänd verifikationsserie.',
    'error.unknown_account' => 'Konto {account} finns inte i kontoplanen (rad {row}).', 'error.too_many_rows' => 'För många rader.',
    'error.description_required' => 'Ange en beskrivning.', 'error.row_missing_account' => 'Alla rader med belopp måste ha ett konto.',
    'error.row_both_sides' => 'En rad kan inte ha både debet och kredit.', 'error.min_two_rows' => 'Minst två rader med belopp krävs.',
    'error.unbalanced' => 'Debet och kredit balanserar inte.', 'error.zero_voucher' => 'Verifikationen saknar belopp.',
    'error.no_year_for_date' => 'Det finns inget räkenskapsår för {date}. Skapa det under Räkenskapsår.', 'error.revision_conflict' => 'Verifikationen har ändrats i ett annat fönster. Ladda om sidan.',
    'error.reversal_locked' => 'Rättade verifikationer och motverifikationer kan inte ändras.', 'error.posted_change_year' => 'En bokförd verifikation kan inte flyttas till ett annat räkenskapsår.',
    'error.posted_change_series' => 'Serien kan inte ändras på en bokförd verifikation.', 'error.already_posted' => 'Verifikationen är redan bokförd.',
    'error.reverse_only_posted' => 'Endast bokförda verifikationer kan rättas.', 'error.already_reversed' => 'Verifikationen är redan rättad.',
    'error.delete_posted' => 'Bokförda verifikationer kan inte tas bort. Använd rättelse i stället.', 'error.period_locked' => 'Perioden är låst ({date}).',
    'error.year_dates' => 'Ogiltiga datum för räkenskapsåret.', 'error.year_whole_months' => 'Räkenskapsåret måste börja den 1:a och sluta sista dagen i en månad.',
    'error.year_too_long' => 'Ett räkenskapsår får vara högst 18 månader.', 'error.year_overlap' => 'Räkenskapsåret överlappar ett befintligt år.',
    'error.no_year' => 'Räkenskapsåret saknas.', 'error.no_previous_year' => 'Det finns inget föregående räkenskapsår.',
    'error.ib_balance_accounts_only' => 'Ingående balanser gäller endast balanskonton (1000–2999).', 'error.ib_unbalanced' => 'Ingående balanser måste summera till noll (differens {diff}).',
    'error.lock_date' => 'Låsdatumet måste ligga inom räkenskapsåret.', 'error.lock_backwards' => 'En låsning kan inte flyttas bakåt.',
    'error.lock_drafts' => 'Det finns {count} utkast i perioden. Bokför eller ta bort dem först.', 'error.account_number' => 'Kontonummer måste vara 1000–9999.',
    'error.account_name' => 'Ange ett kontonamn.', 'error.vat_box' => 'Ogiltig momsruta.', 'error.company_name' => 'Ange företagsnamn.',
    'error.org_nr' => 'Ogiltigt organisationsnummer.', 'error.email' => 'Ogiltig e-postadress.', 'error.role' => 'Ogiltig roll.',
    'error.already_member' => 'Personen har redan tillgång.', 'error.not_found' => 'Hittades inte.', 'error.last_owner' => 'Företaget måste ha minst en ägare.',
    'error.attachment_size' => 'Filen är tom eller större än 20 MB.', 'error.attachment_type' => 'Filtypen stöds inte (PDF, JPG, PNG, WEBP, HEIC).',
    'error.attachment_posted' => 'Underlag på bokförda verifikationer ska sparas och kan inte tas bort.',
    'error.vat_already_settled' => 'Perioden är redan momsredovisad.', 'error.vat_nothing_to_settle' => 'Det finns ingen moms att redovisa i perioden.',
    'error.sie_invalid' => 'Ogiltig SIE-fil ({detail}).', 'error.sie_year_mismatch' => 'Räkenskapsåret i filen stämmer inte med ett befintligt år.',
    'error.sie_year_not_empty' => 'Räkenskapsåret har redan verifikationer.',
];
$months = ['januari', 'februari', 'mars', 'april', 'maj', 'juni', 'juli', 'augusti', 'september', 'oktober', 'november', 'december'];
foreach ($months as $i => $m) {
    $t['month.' . ($i + 1)] = ucfirst($m);
    $t['month.short.' . ($i + 1)] = ucfirst(substr($m, 0, 3));
}
// Kunder (klienter)
$t += [
    'client.client' => 'Kund', 'client.clients' => 'Kunder', 'client.new' => 'Ny kund', 'client.name' => 'Kundnamn',
    'client.name_ph' => 't.ex. Andersson Holding', 'client.admins' => 'Kundadministratörer',
    'client.admin_email' => 'Administratörens e-post', 'client.contact_email' => 'Kontakt-e-post (valfritt)',
    'client.create' => 'Skapa kund', 'client.created' => 'Kunden har skapats och administratören är inbjuden.',
    'client.new_help' => 'En kund är en av dina klienter. Kundens administratör loggar in med sin e-post och kan sedan skapa ett eller flera företag och bjuda in användare.',
    'client.none_admin' => 'Inga kunder ännu. Skapa en kund för att komma igång.',
    'client.confirm_status' => 'Ändra kundens status? En spärrad kund kommer inte åt sina företag.',
    'client.name_required' => 'Ange ett kundnamn.', 'client.last_admin' => 'Kunden måste ha minst en administratör.',
    'client.no_client' => 'Ingen kund', 'client.sub' => 'Kundens företag och administratörer.',
    'client.suspended_note' => 'Kunden är spärrad. Företagen är inte åtkomliga förrän kunden aktiveras igen.',
    'client.no_companies' => 'Inga företag ännu. Skapa det första med knappen ovan.',
    'client.admins_sub' => 'Administratörer kan skapa företag och har full behörighet i alla kundens företag.',
    'client.invite_admin' => 'Bjud in administratör (e-post)',
    'client.company_users_hint' => 'Vill du ge någon åtkomst till ett enskilt företag? Öppna företaget och gå till Användare.',
    'company.none_no_access' => 'Du har inte åtkomst till något företag ännu. Be din administratör om en inbjudan.',
];
$t += [
    'company.is_test' => 'Testföretag', 'company.is_test_help' => 'För att prova systemet. Organisationsnummer behövs inte, och företaget kan raderas helt när du är klar.',
    'company.is_test_off_help' => 'Bocka ur när företaget ska bli ett riktigt företag. Det går inte att ändra tillbaka.',
    'company.test_banner' => 'Det här är ett testföretag. Allt du gör här kan raderas.',
    'company.delete_test' => 'Radera testföretaget', 'company.delete_test_help' => 'Raderar företaget och alla verifikationer, bilagor och rapporter permanent.',
    'company.delete_type_name' => 'Skriv företagets namn ({name}) för att bekräfta', 'company.delete_confirm_mismatch' => 'Namnet stämde inte. Inget raderades.',
    'company.test_deleted' => 'Testföretaget är raderat.', 'company.delete_only_test' => 'Endast testföretag kan raderas.',
    'audit.action.test_deleted' => 'Testföretag raderat',
];
$t += [
    'editor.create_account' => 'Skapa konto', 'editor.create_account_title' => 'Nytt konto i kontoplanen', 'editor.account_number' => 'Kontonummer',
    'editor.account_name' => 'Kontonamn', 'editor.vat_box' => 'Momsruta', 'editor.vat_box_none' => '— Ingen —', 'editor.create' => 'Skapa konto', 'editor.cancel' => 'Avbryt',
    'accounts.already_exists' => 'Konto {number} finns redan.',
];
$t += [
    'editor.ai_read' => 'Läs med AI', 'editor.ai_reading' => 'AI läser underlaget…', 'editor.ai_filled' => 'AI-förslag ifyllt',
    'editor.ai_replace' => 'Ersätta raderna med AI:s förslag?', 'editor.ai_failed' => 'AI kunde inte läsa underlaget:',
    'editor.ai_check' => 'Kontrollera datum, konton och belopp innan du bokför.', 'editor.ai_unknown_accounts' => 'Konton som saknas i kontoplanen:',
    'editor.ai_hint' => 'AI läser kvittot och föreslår verifikationen',
    'ai.not_configured' => 'AI är inte aktiverat (ingen API-nyckel i config.php).', 'ai.unsupported_file' => 'Filtypen kan inte läsas av AI (använd PDF, JPG eller PNG).',
    'ai.api_error' => 'Fel från AI-tjänsten: {error}', 'ai.timeout' => 'AI-tjänsten svarade inte i tid. Försök igen.',
    'ai.refused' => 'AI avböjde att läsa underlaget.', 'ai.unreadable' => 'AI:s svar gick inte att tolka. Försök igen.',
    'audit.action.ai_suggested' => 'AI-förslag från underlag',
];
$t += [
    'accounts.vat_rate' => 'Momssats', 'accounts.vat_rate_none' => '— Ingen automatisk moms —',
    'editor.vat_rate' => 'Momssats', 'editor.vat_row' => 'Moms',
];
$t += [
    'editor.ai_ask' => 'Fråga AI', 'editor.ai_ask_ph' => 'Säg till AI, t.ex. "Betalt med mitt privata AMEX-kort" eller "Det här var representation"',
    'editor.ai_thinking' => 'AI uppdaterar verifikationen…', 'editor.ai_revised' => 'AI har uppdaterat verifikationen',
    'ai.empty_instruction' => 'Skriv vad AI ska göra.', 'audit.action.ai_instructed' => 'AI-instruktion',
];
$t += ['vouchers.prev' => 'Föregående', 'vouchers.next' => 'Nästa', 'vouchers.browse' => 'Bläddra bland verifikationer'];
$t += [
    'editor.dup_file' => 'Det här underlaget finns redan på en annan verifikation:', 'editor.dup_amount' => 'Möjlig dubblett: nästan samma belopp och datum som',
    'nav.menu' => 'Meny', 'editor.take_photo' => 'Ta foto', 'editor.cam_flash_on' => 'Blixt på', 'editor.cam_flash_off' => 'Blixt av', 'editor.cam_no_flash' => 'Webbläsaren kan inte styra blixten här.', 'editor.cam_use_native' => 'Använd telefonens kamera (välj blixt där)', 'editor.cam_failed' => 'Kameran kunde inte startas.', 'editor.row_text_ph' => 'Radtext', 'editor.debit_ph' => 'Debet', 'editor.credit_ph' => 'Kredit',
    'editor.dup_continue' => 'Fortsätt ändå', 'editor.dup_cancel' => 'Avbryt och ta bort underlaget', 'editor.dup_removed' => 'Underlaget togs bort.',
];
return $t;
