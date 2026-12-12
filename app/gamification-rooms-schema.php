<?php
defined('AMV') || exit;
return <<<'SQL'
CREATE FUNCTION gamification_scores() RETURNS jsonb LANGUAGE sql IMMUTABLE AS $$
 SELECT '{"checkin":5,"sponsor":10,"feedback":10,"explore":15,"tracks":10,"afternoon":15,"passport":15,"all_rooms":20}'::jsonb
$$;
ALTER TABLE gamification_settings
 DROP COLUMN scores,
 ADD COLUMN room_source text NOT NULL DEFAULT '',
 ADD COLUMN room_ids jsonb NOT NULL DEFAULT '[]';

-- Carry forward room selections, but do not turn historical session credits into visits.
WITH configured AS (
 SELECT e.id,e.sessionize_id,jsonb_agg(DISTINCT room.value->>'id') AS room_ids
 FROM events e JOIN gamification_sessions s ON s.event_id=e.id AND s.source=e.sessionize_id
 CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(e.agenda->'sessions')='array'
  THEN e.agenda->'sessions' ELSE '[]' END) session
 CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(e.agenda->'rooms')='array'
  THEN e.agenda->'rooms' ELSE '[]' END) room
 WHERE s.points>0 AND session.value->>'id'=s.session_id AND room.value->>'id'=session.value->>'roomId'
 GROUP BY e.id,e.sessionize_id
)
UPDATE gamification_settings g SET room_source=c.sessionize_id,room_ids=c.room_ids
 FROM configured c WHERE g.event_id=c.id;

CREATE TABLE gamification_room_visits (
 event_id bigint NOT NULL, person_id bigint NOT NULL, source text NOT NULL, room_id text NOT NULL,
 scanned_at timestamptz NOT NULL,
 PRIMARY KEY(event_id,person_id,source,room_id,scanned_at),
 FOREIGN KEY(event_id,person_id) REFERENCES people(event_id,id) ON DELETE CASCADE
);

CREATE FUNCTION gamification_all_rooms(
 event_key bigint, recipient bigint, agenda_source text, required_rooms text[], last_room text, last_scan timestamptz
) RETURNS boolean LANGUAGE sql STABLE SET search_path = amv_web, pg_catalog AS $$
 -- Work backwards from the new scan. For each room the latest eligible scan leaves
 -- the most time for the rest of the sequence; earlier scans of that room cannot help.
 WITH RECURSIVE paths(remaining,scanned_at) AS (
  SELECT array_remove(required_rooms,last_room),last_scan
  UNION
  SELECT array_remove(p.remaining,r.room_id),v.scanned_at
  FROM paths p CROSS JOIN LATERAL unnest(p.remaining) AS r(room_id)
  CROSS JOIN LATERAL (
   SELECT scanned_at FROM gamification_room_visits
   WHERE event_id=event_key AND person_id=recipient AND source=agenda_source AND room_id=r.room_id
    AND scanned_at<=p.scanned_at-interval '30 minutes'
   ORDER BY scanned_at DESC LIMIT 1
  ) v
 )
 SELECT EXISTS(SELECT 1 FROM paths WHERE cardinality(remaining)=0)
$$;

DROP FUNCTION gamification_award(bigint,text,text,text,text,text,text,text[]);
DROP TABLE gamification_sessions;
CREATE FUNCTION gamification_award(
 event_key bigint, identity text, activity text, item text DEFAULT '', item_label text DEFAULT '',
 enabled_rooms text[] DEFAULT '{}'
) RETURNS integer LANGUAGE plpgsql SET search_path = amv_web, pg_catalog AS $$
DECLARE
 scores constant jsonb := gamification_scores();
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
 SELECT g.room_ids,g.room_source,e.sessionize_id INTO configured_rooms,configured_source,agenda_source
 FROM gamification_settings g JOIN events e ON e.id=g.event_id
 WHERE g.event_id=event_key AND g.enabled AND NOT e.archived AND NOT e.test_only FOR SHARE OF g;
 IF NOT FOUND THEN RETURN 0; END IF;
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
  IF NOT EXISTS(SELECT 1 FROM gamification_points
    WHERE event_id=event_key AND person_id=recipient AND kind='mission' AND target='all_rooms')
   AND cardinality(enabled_rooms)=(
    SELECT count(DISTINCT room_id) FROM gamification_room_visits
    WHERE event_id=event_key AND person_id=recipient AND source=agenda_source AND room_id=ANY(enabled_rooms)
   ) THEN
   all_rooms := gamification_all_rooms(event_key,recipient,agenda_source,enabled_rooms,item,scanned);
  END IF;
 ELSE
  total := (scores->>activity)::integer;
  INSERT INTO gamification_points(event_id,person_id,kind,target,label,points)
  VALUES(event_key,recipient,activity,item,item_label,total) ON CONFLICT DO NOTHING;
  IF NOT FOUND THEN RETURN 0; END IF;
 END IF;
 IF activity IN ('sponsor','room') THEN
  SELECT count(*) INTO sponsor_count FROM gamification_points
   WHERE event_id=event_key AND person_id=recipient AND kind='sponsor';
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
    WHERE completed ON CONFLICT DO NOTHING RETURNING points
  ) SELECT coalesce(sum(points),0) INTO mission_points FROM awarded;
  total := total+mission_points;
 END IF;
 RETURN total;
END;
$$;
SQL;
