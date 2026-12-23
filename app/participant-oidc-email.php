<?php
declare(strict_types=1);
defined('AMV') || exit;

function participantOidcNormalizeEmail(mixed $value): ?string {
 if(!is_string($value)||strlen($value)>254||!mb_check_encoding($value,'UTF-8'))return null;
 $normalized=strtolower(trim($value));
 return filter_var($normalized,FILTER_VALIDATE_EMAIL)?$normalized:null;
}

function participantOidcEmailNeedsCode(mixed $providerEmail,string $submittedEmail): bool {
 $providerAddress=participantOidcNormalizeEmail($providerEmail);
 $submittedAddress=participantOidcNormalizeEmail($submittedEmail);
 return $providerAddress===null||$submittedAddress===null||!hash_equals($providerAddress,$submittedAddress);
}

function participantOidcNameClaim(mixed $value): string {
 if(!is_string($value)||strlen($value)>400||!mb_check_encoding($value,'UTF-8')||
  str_contains($value,"\0")||mb_strlen($value,'UTF-8')>100)return '';
 return trim($value);
}
