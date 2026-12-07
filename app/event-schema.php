<?php
declare(strict_types=1);
defined('AMV') || exit;

function ensureEventSchema(): void {
 static $ready=false;
 if($ready)return;
 $check="SELECT to_regclass('amv_web.event_headers') AS name";
 if(!one($check)['name']){
  atomic(function()use($check){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($check)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE events ADD COLUMN locality text NOT NULL DEFAULT '',
 ADD COLUMN address text NOT NULL DEFAULT '',
 ADD COLUMN maps_embed text NOT NULL DEFAULT '',
 ADD COLUMN description_html text,
 ADD COLUMN cover_present boolean;
ALTER TABLE people ADD COLUMN registered boolean NOT NULL DEFAULT false;
CREATE TABLE event_headers (
 event_id bigint PRIMARY KEY REFERENCES events(id) ON DELETE CASCADE,
 content bytea NOT NULL CHECK(octet_length(content) BETWEEN 1 AND 4000000)
);
SQL);
   $legacy=one("SELECT 1 FROM pg_catalog.pg_attribute
    WHERE attrelid='people'::regclass AND attname='external_id' AND NOT attisdropped");
   $oldRegistration=$legacy?' OR external_id IS NOT NULL':'';
   query('UPDATE people SET registered=true WHERE portal_account_id IS NOT NULL'.$oldRegistration);
  });
 }
 $cancellationCheck="SELECT 1 FROM pg_catalog.pg_attribute
  WHERE attrelid='people'::regclass AND attname='cancelled_at' AND NOT attisdropped";
 if(!one($cancellationCheck)){
  atomic(function(){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   query('ALTER TABLE people ADD COLUMN IF NOT EXISTS cancelled_at timestamptz');
  });
 }
 $seoCheck="SELECT to_regclass('amv_web.event_slugs_history') AS name";
 if(!one($seoCheck)['name']){
  atomic(function()use($seoCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($seoCheck)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE events ADD COLUMN seo_title text NOT NULL DEFAULT '',
 ADD COLUMN seo_description text NOT NULL DEFAULT '',
 ADD COLUMN public_tags text NOT NULL DEFAULT '',
 ADD COLUMN online_url text NOT NULL DEFAULT '';
CREATE TABLE event_slugs_history (
 slug text PRIMARY KEY, event_id bigint NOT NULL REFERENCES events(id) ON DELETE CASCADE
);
CREATE INDEX event_slugs_history_event ON event_slugs_history(event_id);
SQL);
  });
 }
 $operationsCheck="SELECT to_regclass('amv_web.event_feedback') AS name";
 if(!one($operationsCheck)['name']){
  atomic(function()use($operationsCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($operationsCheck)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE events ADD COLUMN waitlist_enabled boolean NOT NULL DEFAULT false,
 ADD COLUMN reminder_days smallint CHECK(reminder_days BETWEEN 1 AND 30),
 ADD COLUMN feedback_enabled boolean NOT NULL DEFAULT false;
CREATE TABLE event_social_images (
 event_id bigint PRIMARY KEY REFERENCES events(id) ON DELETE CASCADE,
 content bytea NOT NULL CHECK(octet_length(content) BETWEEN 1 AND 4000000),
 hash text NOT NULL, alt text NOT NULL DEFAULT ''
);
CREATE TABLE event_waitlist (
 event_id bigint NOT NULL REFERENCES events(id) ON DELETE CASCADE,
 account_id bigint NOT NULL REFERENCES portal_accounts(id) ON DELETE CASCADE,
 joined_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 offer_until timestamptz,
 expired boolean NOT NULL DEFAULT false,
 PRIMARY KEY(event_id,account_id)
);
CREATE INDEX event_waitlist_order ON event_waitlist(event_id,joined_at,account_id) WHERE NOT expired;
CREATE TABLE event_reminders (
 person_id bigint NOT NULL REFERENCES people(id) ON DELETE CASCADE,
 badge text NOT NULL, starts_at timestamptz NOT NULL, PRIMARY KEY(person_id,badge,starts_at)
);
CREATE TABLE event_personal_agenda (
 event_id bigint NOT NULL REFERENCES events(id) ON DELETE CASCADE,
 account_id bigint NOT NULL REFERENCES portal_accounts(id) ON DELETE CASCADE,
 source text NOT NULL,
 session_id text NOT NULL, PRIMARY KEY(event_id,account_id,source,session_id)
);
CREATE TABLE event_feedback (
 event_id bigint NOT NULL REFERENCES events(id) ON DELETE CASCADE,
 account_id bigint NOT NULL REFERENCES portal_accounts(id) ON DELETE CASCADE,
 rating smallint NOT NULL CHECK(rating BETWEEN 1 AND 5),
 comment text NOT NULL, updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(event_id,account_id)
);
SQL);
  });
 }
 $nextCheck="SELECT to_regclass('amv_web.sponsor_downloads') AS name";
 if(!one($nextCheck)['name']){
  atomic(function()use($nextCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($nextCheck)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE events ADD COLUMN registrations_open_at timestamptz, ADD COLUMN registrations_close_at timestamptz,
 ADD CONSTRAINT event_registration_window CHECK(
  (registrations_open_at IS NULL OR registrations_open_at<coalesce(registrations_close_at,end_at))
  AND (registrations_close_at IS NULL OR registrations_close_at<=end_at));
ALTER TABLE sponsors ADD COLUMN registrants_export boolean NOT NULL DEFAULT false,
 ADD COLUMN logo bytea CHECK(octet_length(logo) BETWEEN 1 AND 2000000);
ALTER TABLE event_waitlist ADD COLUMN notified_at timestamptz;
CREATE TABLE ticket_resends (
 person_id bigint PRIMARY KEY REFERENCES people(id) ON DELETE CASCADE,
 outbox_id bigint NOT NULL, requested_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TABLE sponsor_downloads (
 id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
 event_id bigint NOT NULL, sponsor_id bigint NOT NULL,
 user_id bigint REFERENCES users(id) ON DELETE SET NULL, actor text NOT NULL,
 kind text NOT NULL CHECK(kind IN ('contacts','registrants','present')),
 rows_count integer NOT NULL CHECK(rows_count>=0), downloaded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(event_id,sponsor_id) REFERENCES sponsors(event_id,id) ON DELETE CASCADE
);
CREATE INDEX sponsor_downloads_event_order ON sponsor_downloads(event_id,downloaded_at DESC,id DESC);
SQL);
  });
 }
 $invitesCheck="SELECT to_regclass('amv_web.event_registration_links') AS name";
 if(!one($invitesCheck)['name']){
  atomic(function()use($invitesCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($invitesCheck)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE people ADD COLUMN registration_kind text NOT NULL DEFAULT 'participant'
 CHECK(registration_kind IN ('participant','sponsor','speaker','staff'));
CREATE TABLE event_registration_links (
 event_id bigint NOT NULL REFERENCES events(id) ON DELETE CASCADE,
 kind text NOT NULL CHECK(kind IN ('sponsor','speaker','staff')),
 token text NOT NULL UNIQUE CHECK(token ~ '^[0-9a-f]{64}$'),
 PRIMARY KEY(event_id,kind)
);
SQL);
  });
 }
 $fieldsCheck="SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid='events'::regclass AND attname='registration_fields' AND NOT attisdropped";
 if(!one($fieldsCheck)){
  atomic(function()use($fieldsCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($fieldsCheck))return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE events ADD COLUMN registration_fields jsonb NOT NULL DEFAULT '{}';
ALTER TABLE people ADD COLUMN registration_answers jsonb NOT NULL DEFAULT '{}';
SQL);
  });
 }
 $reminderCheck="SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid='events'::regclass AND attname='reminder_body' AND NOT attisdropped";
 if(!one($reminderCheck)){
  atomic(function(){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   query('ALTER TABLE events ADD COLUMN IF NOT EXISTS reminder_body text NOT NULL DEFAULT \'\'');
  });
 }
 $offerCheck="SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid='events'::regclass AND attname='waitlist_offer_hours' AND NOT attisdropped";
 if(!one($offerCheck)){
  atomic(function()use($offerCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($offerCheck))return;
   query('ALTER TABLE events ADD COLUMN waitlist_offer_hours smallint NOT NULL DEFAULT 24 CHECK(waitlist_offer_hours BETWEEN 1 AND 168)');
   query('ALTER TABLE event_waitlist ADD COLUMN manual_offer boolean NOT NULL DEFAULT false, ADD COLUMN priority bigint NOT NULL DEFAULT 0');
  });
 }
 $shortInviteCheck="SELECT 1 FROM pg_catalog.pg_constraint WHERE conrelid='event_registration_links'::regclass
  AND conname='event_registration_links_token_format'";
 if(!one($shortInviteCheck)){
  atomic(function()use($shortInviteCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($shortInviteCheck))return;
   query("ALTER TABLE event_registration_links DROP CONSTRAINT event_registration_links_token_check,
    ADD CONSTRAINT event_registration_links_token_format CHECK(token ~ '^([A-Za-z0-9]{5}|[0-9a-f]{64})$')");
  });
 }
 $standCheck="SELECT to_regclass('amv_web.contact_assignments') AS name";
 if(!one($standCheck)['name']){
  atomic(function()use($standCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($standCheck)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE contacts
 ADD COLUMN captured_by bigint REFERENCES users(id) ON DELETE SET NULL,
 ADD COLUMN tags text NOT NULL DEFAULT '' CHECK(char_length(tags)<=340),
 ADD COLUMN follow_up text NOT NULL DEFAULT 'pending' CHECK(follow_up IN ('pending','in_progress','completed'));
CREATE TABLE contact_assignments (
 sponsor_id bigint NOT NULL, person_id bigint NOT NULL, user_id bigint NOT NULL,
 PRIMARY KEY(sponsor_id,person_id),
 FOREIGN KEY(sponsor_id,person_id) REFERENCES contacts(sponsor_id,person_id) ON DELETE CASCADE,
 FOREIGN KEY(user_id,sponsor_id) REFERENCES sponsor_users(user_id,sponsor_id) ON DELETE CASCADE
);
CREATE INDEX contact_assignments_member ON contact_assignments(user_id,sponsor_id);
CREATE INDEX contacts_recent ON contacts(sponsor_id,captured DESC,person_id DESC);
SQL);
  });
 }
 $offlineCheck="SELECT to_regclass('amv_web.desk_scan_receipts') AS name";
 if(!one($offlineCheck)['name']){
  atomic(function()use($offlineCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($offlineCheck)['name'])return;
   $GLOBALS['db']->exec(<<<'SQL'
ALTER TABLE events ADD COLUMN agenda_attempted timestamptz, ADD COLUMN agenda_sync_error text;
CREATE TABLE desk_stations (
 event_id bigint NOT NULL REFERENCES events(id) ON DELETE CASCADE,
 user_id bigint NOT NULL REFERENCES users(id) ON DELETE CASCADE,
 station text NOT NULL, seen timestamptz NOT NULL,
 pending integer NOT NULL CHECK(pending BETWEEN 0 AND 500),
 PRIMARY KEY(event_id,user_id,station)
);
CREATE TABLE desk_scan_receipts (
 event_id bigint NOT NULL,user_id bigint NOT NULL,station text NOT NULL,scan text NOT NULL,
 outcome text NOT NULL CHECK(outcome IN ('recorded','duplicate','invalid')),
 person_id bigint REFERENCES people(id) ON DELETE SET NULL,
 received timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(event_id,user_id,station,scan),
 FOREIGN KEY(event_id,user_id,station) REFERENCES desk_stations(event_id,user_id,station) ON DELETE CASCADE
);
CREATE INDEX desk_scan_recent_duplicates ON desk_scan_receipts(event_id,received DESC) WHERE outcome='duplicate';
SQL);
  });
 }
 $consentCheck="SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid='people'::regclass
  AND attname='sharing_registrants' AND NOT attisdropped";
 if(!one($consentCheck)){
  atomic(function()use($consentCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(!one($consentCheck))query('ALTER TABLE people ADD COLUMN sharing_registrants boolean NOT NULL DEFAULT false');
  });
 }
 $featuredImageCheck="SELECT to_regclass('amv_web.event_featured_images') AS name";
 if(one($featuredImageCheck)['name']){
  atomic(function()use($featuredImageCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(!one($featuredImageCheck)['name'])return;
   query("INSERT INTO event_social_images(event_id,content,hash)
    SELECT event_id,content,encode(sha256(content),'hex') FROM event_featured_images
    ON CONFLICT(event_id) DO NOTHING");
   query('ALTER TABLE event_featured_images RENAME TO event_featured_images_legacy');
  });
 }
 $legacyAnswersCheck="SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid='people'::regclass
  AND attname IN ('meal_request','registration_notes') AND NOT attisdropped LIMIT 1";
 if(one($legacyAnswersCheck)){
  atomic(function()use($legacyAnswersCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($legacyAnswersCheck))query('ALTER TABLE people DROP COLUMN IF EXISTS meal_request, DROP COLUMN IF EXISTS registration_notes');
  });
 }
 $imageVariantsCheck="SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid='event_social_images'::regclass
  AND attname='optimized' AND NOT attisdropped";
 if(!one($imageVariantsCheck)){
  atomic(function()use($imageVariantsCheck){
   query("SET LOCAL lock_timeout='4s'");
   query('SELECT pg_advisory_xact_lock(68170433)');
   if(one($imageVariantsCheck))return;
   foreach(['event_headers','event_social_images'] as $table)
    query("ALTER TABLE $table ADD COLUMN compact bytea CHECK(octet_length(compact) BETWEEN 1 AND 4000000),
     ADD COLUMN optimized boolean NOT NULL DEFAULT false");
  });
 }
 $ready=true;
}
