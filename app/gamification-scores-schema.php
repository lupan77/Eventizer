<?php
defined('AMV') || exit;
return <<<'SQL'
ALTER TABLE gamification_settings
 ADD COLUMN IF NOT EXISTS scores jsonb NOT NULL DEFAULT gamification_scores(),
 ALTER COLUMN scores SET DEFAULT gamification_scores();
UPDATE gamification_settings SET scores=gamification_scores() || scores
 WHERE NOT scores ?& ARRAY(SELECT jsonb_object_keys(gamification_scores()));

CREATE TABLE IF NOT EXISTS gamification_sponsor_visits (
 event_id bigint NOT NULL, person_id bigint NOT NULL, sponsor_id text NOT NULL,
 PRIMARY KEY(event_id,person_id,sponsor_id),
 FOREIGN KEY(event_id,person_id) REFERENCES people(event_id,id) ON DELETE CASCADE
);
INSERT INTO gamification_sponsor_visits(event_id,person_id,sponsor_id)
 SELECT event_id,person_id,target FROM gamification_points WHERE kind='sponsor' ON CONFLICT DO NOTHING;

DROP FUNCTION IF EXISTS gamification_award(bigint,text,text,text,text,text[]);
CREATE OR REPLACE FUNCTION gamification_award(
 event_key bigint, identity text, activity text, item text DEFAULT '', item_label text DEFAULT '',
 enabled_rooms text[] DEFAULT '{}', checked_at timestamptz DEFAULT NULL
) RETURNS integer LANGUAGE plpgsql SET search_path = amv_web, pg_catalog AS $$
DECLARE
 scores jsonb;
 configured_rooms jsonb;
 configured_source text;
 agenda_source text;
 recipient bigint;
 total integer := 0;
 mission_points integer;
 sponsor_count integer;
 room_count integer;
 has_afternoon boolean := false;
 all_rooms boolean := false;
 scanned timestamptz;
BEGIN
 SELECT g.scores,g.room_ids,g.room_source,e.sessionize_id INTO scores,configured_rooms,configured_source,agenda_source
 FROM gamification_settings g JOIN events e ON e.id=g.event_id
 WHERE g.event_id=event_key AND g.enabled AND NOT e.test_only
 AND (NOT e.archived OR (activity='checkin' AND checked_at<=e.archived_at)) FOR SHARE OF g;
 IF NOT FOUND THEN RETURN 0; END IF;
 IF activity<>'room' THEN
  total := coalesce((scores->>activity)::integer,0);
  IF total=0 AND activity<>'sponsor' THEN RETURN 0; END IF;
 END IF;
 recipient := gamification_person(event_key,identity);
 IF recipient IS NULL THEN RETURN 0; END IF;
 PERFORM 1 FROM people WHERE event_id=event_key AND id=recipient FOR KEY SHARE;
 IF NOT FOUND THEN RETURN 0; END IF;
 PERFORM pg_advisory_xact_lock(hashtextextended('gamification:' || recipient, 0));
 IF activity='room' THEN
  IF agenda_source<>configured_source OR NOT (configured_rooms ? item) OR NOT (item=ANY(enabled_rooms))
   THEN RETURN 0; END IF;
  scanned := clock_timestamp();
  INSERT INTO gamification_room_visits VALUES(event_key,recipient,agenda_source,item,scanned) ON CONFLICT DO NOTHING;
  IF NOT FOUND THEN RETURN 0; END IF;
  has_afternoon := (scanned AT TIME ZONE 'Europe/Rome')::time >= time '12:00';
  IF (scores->>'all_rooms')::integer>0 AND NOT EXISTS(SELECT 1 FROM gamification_points
    WHERE event_id=event_key AND person_id=recipient AND kind='mission' AND target='all_rooms')
   AND cardinality(enabled_rooms)=(
    SELECT count(DISTINCT room_id) FROM gamification_room_visits
    WHERE event_id=event_key AND person_id=recipient AND source=agenda_source AND room_id=ANY(enabled_rooms)
   ) THEN
   all_rooms := gamification_all_rooms(event_key,recipient,agenda_source,enabled_rooms,item,scanned);
  END IF;
 ELSIF activity='sponsor' THEN
  INSERT INTO gamification_sponsor_visits VALUES(event_key,recipient,item) ON CONFLICT DO NOTHING;
  IF NOT FOUND THEN RETURN 0; END IF;
 END IF;
 IF activity<>'room' AND total>0 THEN
  INSERT INTO gamification_points(event_id,person_id,kind,target,label,points,earned_at)
  VALUES(event_key,recipient,activity,item,item_label,total,coalesce(checked_at,clock_timestamp()))
  ON CONFLICT DO NOTHING;
  IF NOT FOUND THEN RETURN 0; END IF;
 END IF;
 IF activity IN ('sponsor','room') THEN
  SELECT count(*) INTO sponsor_count FROM gamification_sponsor_visits
   WHERE event_id=event_key AND person_id=recipient;
  SELECT count(DISTINCT room_id) INTO room_count FROM gamification_room_visits
   WHERE event_id=event_key AND person_id=recipient AND source=agenda_source;
  WITH awarded AS (
   INSERT INTO gamification_points(event_id,person_id,kind,target,points)
    SELECT event_key,recipient,'mission',mission,(scores->>mission)::integer
    FROM (VALUES
     ('explore',sponsor_count>=2 AND room_count>=2),
     ('tracks',activity='room' AND room_count>=2),
     ('afternoon',has_afternoon),
     ('passport',activity='sponsor' AND sponsor_count>=4),
     ('all_rooms',all_rooms)
    ) missions(mission,completed)
    WHERE completed AND (scores->>mission)::integer>0 ON CONFLICT DO NOTHING RETURNING points
  ) SELECT coalesce(sum(points),0) INTO mission_points FROM awarded;
  total := total+mission_points;
 END IF;
 RETURN total;
END;
$$;

CREATE OR REPLACE FUNCTION gamification_on_checkin() RETURNS trigger LANGUAGE plpgsql
 SET search_path = amv_web, pg_catalog AS $$
BEGIN
 IF NEW.eligible AND NEW.registered AND NEW.checked_in IS NOT NULL THEN
  IF TG_OP='INSERT' OR OLD.checked_in IS NULL THEN
   PERFORM gamification_award(NEW.event_id,p.identity_email,'checkin',checked_at=>NEW.checked_in)
    FROM gamification_people p JOIN events e ON e.id=p.event_id WHERE p.id=NEW.id AND NOT e.archived;
  END IF;
 END IF;
 RETURN NULL;
END;
$$;
SQL;
