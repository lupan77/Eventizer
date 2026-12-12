<?php
defined('AMV') || exit;
return <<<'SQL'
CREATE FUNCTION gamification_scores() RETURNS jsonb LANGUAGE sql IMMUTABLE AS $$
 SELECT '{"checkin":5,"sponsor":10,"feedback":10,"explore":15,"tracks":10,"afternoon":15,"passport":15,"all_rooms":20}'::jsonb
$$;
ALTER TABLE gamification_settings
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
SQL;
