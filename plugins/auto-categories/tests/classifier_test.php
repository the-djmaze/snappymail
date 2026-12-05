<?php
/** The rules on typical family mail, the learning from corrections, and reading an email: php tests/classifier_test.php */
require __DIR__ . '/../Classifier.php';

use AutoCategoriesClassifier as C;

$iFailed = 0;
function check(bool $b, string $sWhat) : void
{
	global $iFailed;
	echo ($b ? 'ok   ' : 'FAIL ') . $sWhat . "\n";
	$b || $iFailed++;
}
function mail_(string $sender, string $subject, string $text = '', array $headers = array()) : array
{
	return array('sender' => $sender, 'subject' => $subject, 'text' => $text, 'headers' => $headers);
}

// the rules on family mail
$lu = array('list-unsubscribe' => '<x>');
foreach (array(
	array(mail_('Luce e Gas <fatture@lucegas.example>', 'La tua bolletta di novembre è disponibile', 'Importo 84,30 €. Scadenza 5 dicembre.', $lu), 'bills'),
	array(mail_('Segreteria <segreteria@ic.example>', 'Uscita didattica: autorizzazione', 'Gentili famiglie, gli alunni…'), 'school'),
	array(mail_('Corriere <noreply@corriere.example>', 'Il tuo pacco è in consegna oggi', 'Segui la spedizione'), 'shipping'),
	array(mail_('Banca <info@banca.example>', 'Estratto conto di ottobre', 'Movimenti e saldo del conto'), 'bank'),
	array(mail_('Negozio <offerte@shop.example>', 'Solo per oggi: -30% su tutto', 'Approfitta degli sconti', $lu), 'promotions'),
	array(mail_('Instagram <no-reply@mail.instagram.com>', 'Anna ha iniziato a seguirti', 'Guarda il profilo', $lu), 'social'),
	array(mail_('LinkedIn <messages-noreply@linkedin.com>', 'Hai un nuovo invito', 'Accetta il collegamento', $lu), 'social'),
	array(mail_('Servizio <no-reply@servizio.example>', 'Il tuo codice di verifica', 'Usa questo codice OTP per l\'accesso'), 'account'),
	array(mail_('Account <security@app.example>', 'Nuovo accesso al tuo account', 'Abbiamo rilevato un accesso da un nuovo dispositivo'), 'account'),
	array(mail_('Negozio <noreply@shop.example>', 'Reimposta la password', 'Clicca per reimpostare la password'), 'account'),
	array(mail_('Palestra <info@palestra.example>', 'Conferma la tua registrazione', 'Clicca per attivare l\'account'), 'account'),
	array(mail_('Mamma <mamma@example.it>', 'Foto di domenica', 'Ti mando quelle venute meglio'), ''),
) as [$m, $want]) {
	check(C::classify($m, array())[0] === $want, 'rules: ' . $m['subject'] . ' → ' . ($want ?: 'none'));
}

check(C::norm('NOVITÀ Più') === 'novita piu', 'accents and case do not matter');
check(C::domain('a@news.shop.example.it') === 'shop.example.it', 'a domain is its last three parts');

// corrections are learned: the next ones from the same senders follow them
$brain = array();
$bill = mail_('Rete <avvisi@retegas.example>', 'Nuova offerta per te', 'Scopri le nostre promozioni');
$mum = mail_('Mamma <mamma@example.it>', 'Ciao', 'Come state?');
check(C::classify($bill, $brain)[0] === 'promotions', 'before: an offer');
C::teach($brain, $bill, 'bills');
C::teach($brain, $mum, 'school');
check(C::classify(mail_('Rete <avvisi@retegas.example>', 'Altra offerta imperdibile', 'Approfitta'), $brain) === array('bills', 'sender'), 'after: what was taught, by sender');
check(C::classify(mail_('Mamma <mamma@example.it>', 'Pranzo', 'Domenica?'), $brain)[0] === 'school', 'after: mum too');

// taking the category off teaches "none"
$brain = array();
$a = mail_('Club <news@club.example>', 'Newsletter di novembre', 'Le novità del mese');
check(C::classify($a, $brain)[0] === 'promotions', 'a newsletter is advertising');
C::teach($brain, $a, C::NONE);
check(C::classify(mail_('Club <news@club.example>', 'Newsletter di dicembre', 'Le novità del mese'), $brain)[0] === '', '…until taught it is not');

// a whole domain after two addresses
$brain = array();
C::teach($brain, mail_('A <a@ic-roma.example>', 'Avviso', 'testo'), 'school');
check(C::classify(mail_('C <c@ic-roma.example>', 'Orari', 'testo'), $brain)[0] === '', 'one address is not the domain');
C::teach($brain, mail_('B <b@ic-roma.example>', 'Comunicazione', 'testo'), 'school');
check(C::classify(mail_('C <c@ic-roma.example>', 'Orari', 'testo'), $brain) === array('school', 'domain'), 'two addresses are');

// the learned words, once there are enough examples
$brain = array();
for ($i = 0; $i < 4; $i++) {
	C::teach($brain, mail_("p$i@pizzeria$i.example", 'Il tuo ordine di pizza margherita', 'Pizza in arrivo'), 'shipping');
	C::teach($brain, mail_("c$i@circolo$i.example", 'Torneo di burraco', 'Iscrizioni aperte al torneo'), 'social');
}
check(C::classify(mail_('x@nuova-pizzeria.example', 'Pizza margherita ordinata', ''), $brain) === array('shipping', 'learned'), 'learned words');
$brain['examples'] = array_fill(0, C::MAX_EXAMPLES + 5, array('bills', array()));
C::teach($brain, mail_('z@z.example', 'x'), 'bills');
check(count($brain['examples']) === C::MAX_EXAMPLES, 'examples are capped');

// reading an email
$p = C::parse("From: =?UTF-8?Q?Banca_Pi=C3=B9?= <x@banca.example>\r\nSubject: Avviso\r\nContent-Type: text/html; charset=utf-8\r\n",
	'<p>Il tuo <b>estratto conto</b> &egrave; pronto</p><style>p{}</style>');
check(str_contains($p['text'], 'estratto conto') && str_contains($p['text'], 'è') && !str_contains($p['text'], '<') && !str_contains($p['text'], 'p{}'), 'HTML-only mail is read');
check($p['sender'] === 'Banca Più <x@banca.example>', 'encoded sender decoded');

$sHead = "From: a@b.example\r\nSubject: =?iso-8859-1?Q?Novit=E0?=\r\nList-Unsubscribe:\r\n <mailto:x@y>\r\n"
	. "Content-Type: multipart/alternative;\r\n boundary=\"BB\"\r\n";
$sBody = "preamble\r\n--BB\r\nContent-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
	. "Caff=E8 pronto =\r\nper te\r\n--BB\r\nContent-Type: text/html\r\n\r\n<b>html</b>\r\n--BB--\r\n";
$p = C::parse($sHead, $sBody);
check($p['subject'] === 'Novità', 'latin-1 subject');
check($p['text'] === 'Caffè pronto per te', 'multipart: the plain part, QP and charset decoded: ' . $p['text']);
check($p['headers']['list-unsubscribe'] === '<mailto:x@y>', 'folded header joined');

$sHead = "From: a@b.example\r\nContent-Type: multipart/mixed; boundary=X\r\n";
$sBody = "--X\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
	. chunk_split(base64_encode('<p>Pacco spedito</p>')) . "--X\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment\r\n\r\nJVBER\r\n--X--\r\n";
check(C::parse($sHead, $sBody)['text'] === 'Pacco spedito', 'base64 HTML part, attachment skipped');
check(C::parse($sHead, substr($sBody, 0, 90))['text'] !== null, 'a body cut short does not break');

echo $iFailed ? "$iFailed failed\n" : "all passed\n";
exit($iFailed ? 1 : 0);
