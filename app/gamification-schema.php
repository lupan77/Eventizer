<?php
defined('AMV') || exit;
return <<<'SQL'
CREATE TABLE gamification_settings (
 event_id bigint PRIMARY KEY REFERENCES events(id) ON DELETE CASCADE,
 enabled boolean NOT NULL DEFAULT false,
 scores jsonb NOT NULL
);
CREATE TABLE gamification_sessions (
 event_id bigint NOT NULL REFERENCES gamification_settings(event_id) ON DELETE CASCADE,
 source text NOT NULL, session_id text NOT NULL,
 points smallint NOT NULL CHECK(points BETWEEN 0 AND 1000),
 PRIMARY KEY(event_id,source,session_id)
);
CREATE TABLE gamification_points (
 event_id bigint NOT NULL, person_id bigint NOT NULL,
 kind text NOT NULL CHECK(kind IN ('checkin','sponsor','session','feedback','mission')),
 target text NOT NULL DEFAULT '', label text NOT NULL DEFAULT '',
 points smallint NOT NULL CHECK(points BETWEEN 1 AND 1000),
 period text NOT NULL DEFAULT '', tracks text[] NOT NULL DEFAULT '{}',
 earned_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(event_id,person_id,kind,target),
 FOREIGN KEY(event_id,person_id) REFERENCES people(event_id,id) ON DELETE CASCADE
);
CREATE TABLE gamification_leaderboard (
 event_id bigint NOT NULL, person_id bigint NOT NULL,
 PRIMARY KEY(event_id,person_id),
 FOREIGN KEY(event_id,person_id) REFERENCES people(event_id,id) ON DELETE CASCADE
);
CREATE VIEW gamification_people AS
 SELECT p.event_id,p.id,p.first_name,p.last_name,p.eligible,p.registered,
  coalesce(a.identity_email,lower(btrim(p.email))) AS identity_email
 FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
 WHERE a.id IS NULL OR NOT a.test_only;

CREATE FUNCTION gamification_person(bigint,text) RETURNS bigint LANGUAGE sql STABLE
 SET search_path = amv_web, pg_catalog AS $$
 SELECT min(p.id) FROM gamification_people p WHERE p.event_id=$1 AND p.identity_email=$2 AND $2<>''
$$;

CREATE FUNCTION gamification_award(
 event_key bigint, identity text, activity text, item text DEFAULT '', item_label text DEFAULT '',
 session_source text DEFAULT '', session_period text DEFAULT '', session_tracks text[] DEFAULT '{}'
) RETURNS integer LANGUAGE plpgsql SET search_path = amv_web, pg_catalog AS $$
DECLARE
 settings jsonb;
 recipient bigint;
 value integer;
 sponsor_count integer;
 session_count integer;
 period_completed boolean;
 track_completed boolean;
BEGIN
 SELECT g.scores INTO settings FROM gamification_settings g JOIN events e ON e.id=g.event_id
 WHERE g.event_id=event_key AND g.enabled AND NOT e.archived AND NOT e.test_only FOR SHARE OF g;
 IF NOT FOUND THEN RETURN 0; END IF;
 IF activity='session' THEN
  SELECT s.points INTO value FROM gamification_sessions s
  WHERE s.event_id=event_key AND s.source=session_source AND s.session_id=item;
  item := session_source || ':' || item;
 ELSE
  value := (settings->>activity)::integer;
 END IF;
 IF coalesce(value,0)=0 THEN RETURN 0; END IF;
 recipient := gamification_person(event_key,identity);
 IF recipient IS NULL THEN RETURN 0; END IF;
 PERFORM 1 FROM people WHERE event_id=event_key AND id=recipient FOR KEY SHARE;
 IF NOT FOUND THEN RETURN 0; END IF;
 PERFORM pg_advisory_xact_lock(hashtextextended('gamification:' || recipient, 0));
 INSERT INTO gamification_points(event_id,person_id,kind,target,label,points,period,tracks)
 VALUES(event_key,recipient,activity,item,item_label,value,session_period,session_tracks)
 ON CONFLICT DO NOTHING;
 IF NOT FOUND THEN RETURN 0; END IF;
 IF activity IN ('sponsor','session') THEN
  SELECT count(*) FILTER(WHERE kind='sponsor'),count(*) FILTER(WHERE kind='session')
  INTO sponsor_count,session_count FROM gamification_points
  WHERE event_id=event_key AND person_id=recipient;
  IF activity='session' THEN
   WITH visits AS (
    SELECT target,period,tracks FROM gamification_points
    WHERE event_id=event_key AND person_id=recipient AND kind='session'
   ), matches AS (
    SELECT a.target AS first,b.target AS second,a.period<>b.period AS different_periods,EXISTS(
     SELECT 1 FROM unnest(a.tracks) ta(track),unnest(b.tracks) tb(track) WHERE ta.track<>tb.track
    ) AS different_tracks
    FROM visits a JOIN visits b ON a.target<b.target
   )
   SELECT coalesce(bool_or(different_periods) AND NOT bool_or(different_periods AND first<>item AND second<>item),false),
    coalesce(bool_or(different_tracks) AND NOT bool_or(different_tracks AND first<>item AND second<>item),false)
   INTO period_completed,track_completed FROM matches;
  END IF;
  INSERT INTO gamification_points(event_id,person_id,kind,target,points)
   SELECT event_key,recipient,'mission',mission,(settings->>mission)::integer
   FROM (VALUES
    ('explore',(activity='sponsor' AND sponsor_count=2 AND session_count>=2)
      OR (activity='session' AND session_count=2 AND sponsor_count>=2)),
    ('tracks',track_completed),
    ('afternoon',period_completed),
    ('passport',activity='sponsor' AND sponsor_count=4)
   ) missions(mission,completed)
   WHERE completed AND coalesce((settings->>mission)::integer,0)>0
   ON CONFLICT DO NOTHING;
 END IF;
 RETURN value;
END;
$$;

CREATE FUNCTION gamification_on_checkin() RETURNS trigger LANGUAGE plpgsql
 SET search_path = amv_web, pg_catalog AS $$
BEGIN
 IF NEW.eligible AND NEW.registered AND NEW.checked_in IS NOT NULL THEN
  IF TG_OP='INSERT' OR OLD.checked_in IS NULL THEN
   PERFORM gamification_award(NEW.event_id,p.identity_email,'checkin')
    FROM gamification_people p WHERE p.id=NEW.id;
  END IF;
 END IF;
 RETURN NULL;
END;
$$;
CREATE TRIGGER gamification_checkin AFTER INSERT OR UPDATE OF checked_in ON people
 FOR EACH ROW EXECUTE FUNCTION gamification_on_checkin();

CREATE FUNCTION gamification_on_contact() RETURNS trigger LANGUAGE plpgsql
 SET search_path = amv_web, pg_catalog AS $$
BEGIN
 PERFORM gamification_award(NEW.event_id,p.identity_email,'sponsor',NEW.sponsor_id::text,s.name)
 FROM gamification_people p JOIN sponsors s ON s.id=NEW.sponsor_id AND s.event_id=p.event_id
 WHERE p.id=NEW.person_id AND p.eligible AND p.registered;
 RETURN NULL;
END;
$$;
CREATE TRIGGER gamification_contact AFTER INSERT ON contacts
 FOR EACH ROW EXECUTE FUNCTION gamification_on_contact();

CREATE FUNCTION gamification_on_feedback() RETURNS trigger LANGUAGE plpgsql
 SET search_path = amv_web, pg_catalog AS $$
BEGIN
 PERFORM gamification_award(NEW.event_id,a.identity_email,'feedback')
 FROM portal_accounts a WHERE a.id=NEW.account_id AND NOT a.test_only;
 RETURN NULL;
END;
$$;
CREATE TRIGGER gamification_feedback AFTER INSERT ON event_feedback
 FOR EACH ROW EXECUTE FUNCTION gamification_on_feedback();
SQL;
