<?php
declare(strict_types=1);
defined('AMV') || exit;

const EMAIL_CODE_DEFAULT_MINUTES=7;
const EMAIL_CODE_MIN_MINUTES=3;
const EMAIL_CODE_MAX_MINUTES=10;
const EMAIL_CODE_DIGITS=6;
const EMAIL_CODE_ATTEMPTS=5;

function emailCodeHash(array $challenge,string $code): string {
 global $cfg;
 return hash_hmac('sha256',implode('|',[$challenge['purpose'],$challenge['email'],$challenge['nonce'],$code]),$cfg['secret']);
}

function emailCodeMinutes(array $settings): int {
 $minutes=filter_var($settings['code_minutes']??EMAIL_CODE_DEFAULT_MINUTES,FILTER_VALIDATE_INT,
  ['options'=>['min_range'=>EMAIL_CODE_MIN_MINUTES,'max_range'=>EMAIL_CODE_MAX_MINUTES]]);
 if($minutes===false)throw new DomainException('Imposta una durata dei codici email tra '.EMAIL_CODE_MIN_MINUTES.' e '.EMAIL_CODE_MAX_MINUTES.' minuti.');
 return $minutes;
}

function emailCodeChallenge(string $purpose,string $address,array $settings=[]): array {
 $code=str_pad((string)random_int(0,10**EMAIL_CODE_DIGITS-1),EMAIL_CODE_DIGITS,'0',STR_PAD_LEFT);
 $minutes=emailCodeMinutes($settings);
 $challenge=['purpose'=>$purpose,'email'=>$address,'nonce'=>bin2hex(random_bytes(16)),
  'expires'=>time()+$minutes*60,'minutes'=>$minutes,'attempts'=>0];
 return $challenge+['hash'=>emailCodeHash($challenge,$code),'code'=>$code];
}

function queueAccessEmailCode(array $settings,array $challenge): int {
 $product=PRODUCT_NAME;
 $body=<<<TEXT
Hai richiesto di accedere a $product, il portale
per la gestione degli eventi delle community.

Il tuo codice di verifica è:

{$challenge['code']}

Il codice è valido per {$challenge['minutes']} minuti e può essere
utilizzato una sola volta.

Inseriscilo nella pagina di accesso che hai
aperto nel browser.

Se non hai richiesto tu questo codice, puoi
ignorare questa comunicazione.

Non condividere il codice con altre persone.

Il team di $product
TEXT;
 return queuePortalMail($settings,'code',$challenge['email'],$product.' - Il tuo codice di accesso',$body,$challenge['expires']);
}

function queueEmailCode(array $settings,array $challenge,string $subject,string $intro): int {
 return queuePortalMail($settings,'code',$challenge['email'],$subject,
  "$intro: ".$challenge['code'].".\n\nScade tra ".$challenge['minutes'].
  ' minuti. Inseriscilo nella pagina del portale aperta nel browser. Se non hai richiesto il codice, ignora questa email.',
  $challenge['expires']);
}

function emailCodeInput(): string {
 return in('Codice di '.EMAIL_CODE_DIGITS.' cifre','code','','text',true,
  'inputmode=numeric autocomplete=one-time-code pattern="[0-9]{'.EMAIL_CODE_DIGITS.'}" maxlength='.EMAIL_CODE_DIGITS);
}

function emailCodeAvailable(array $challenge): bool {
 return isset($challenge['nonce'])&&$challenge['expires']>time()&&$challenge['attempts']<EMAIL_CODE_ATTEMPTS;
}

function verifyEmailCode(array $challenge): bool {
 $scope='email-code-'.$challenge['purpose'];
 if(!rateAttempt($scope.'-ip',$_SERVER['REMOTE_ADDR']??'',60)||!rateAttempt($scope.'-address',$challenge['email'],12))
  error(429,'Troppi tentativi. Riprova tra dieci minuti.');
 $code=field('code',32);
 return preg_match('/\A[0-9]{'.EMAIL_CODE_DIGITS.'}\z/',$code)&&hash_equals($challenge['hash'],emailCodeHash($challenge,$code));
}

function emailCodeCurrent(array $challenge): bool {
 return one("SELECT 1 FROM mail_outbox WHERE id=? AND kind='code' AND recipient=? AND expires_at>clock_timestamp()",
  [$challenge['outbox_id'],$challenge['email']])!==null;
}
