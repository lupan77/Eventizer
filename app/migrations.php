<?php
declare(strict_types=1);
defined('AMV') || exit;

const PORTAL_SCHEMA_VERSION=5;

function portalSchemaVersion(): int {
 if(!one("SELECT to_regclass('amv_web.portal_schema_version') AS name")['name'])return 0;
 return (int)(one('SELECT version FROM portal_schema_version WHERE singleton')['version']??0);
}

function requirePortalSchema(): void {
 if(portalSchemaVersion()!==PORTAL_SCHEMA_VERSION)
  throw new DomainException('Schema del database non allineato. Esegui php app/migrate.php prima di riaprire il portale.');
}

function migratePortalSchema(): bool {
 require_once __DIR__.'/account-schema.php';
 require_once __DIR__.'/event-schema.php';
 require_once __DIR__.'/mail-queue.php';
 if(!flag(one('SELECT pg_try_advisory_lock(68170437) AS acquired')['acquired']))
  throw new DomainException('Un aggiornamento dello schema è già in corso.');
 try{
  $version=portalSchemaVersion();
  if($version===PORTAL_SCHEMA_VERSION)return false;
  if($version>PORTAL_SCHEMA_VERSION)throw new DomainException('Lo schema appartiene a una versione più recente del portale.');
  ensureAccountSchema();
  ensureEventSchema();
  ensureMailQueue();
  atomic(function()use($version){
   query("SET LOCAL lock_timeout='4s'");
   query('ALTER TABLE events ADD COLUMN IF NOT EXISTS featured boolean NOT NULL DEFAULT false');
   query("ALTER TABLE events ADD COLUMN IF NOT EXISTS contact_email varchar(254) NOT NULL DEFAULT ''");
   query('ALTER TABLE users ALTER COLUMN password_hash DROP NOT NULL');
   query("CREATE TABLE IF NOT EXISTS mail_campaign_image_cleanup (
    token text PRIMARY KEY CHECK(token ~ '^[a-f0-9]{32}$')
   )");
   query('CREATE TABLE IF NOT EXISTS portal_schema_version (
    singleton boolean PRIMARY KEY DEFAULT true CHECK(singleton),version integer NOT NULL
   )');
   if($version<5)query('UPDATE portal_accounts SET announcements=true
    WHERE NOT test_only AND NOT announcements AND preference_at IS NULL');
   query('INSERT INTO portal_schema_version(singleton,version) VALUES(true,?)
    ON CONFLICT(singleton) DO UPDATE SET version=excluded.version',[PORTAL_SCHEMA_VERSION]);
  });
  return true;
 }finally{
  query('SELECT pg_advisory_unlock(68170437)');
 }
}
