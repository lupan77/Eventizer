<?php
defined('AMV') || exit;
return <<<'SQL'
ALTER TABLE gamification_settings
 ADD COLUMN IF NOT EXISTS scores jsonb NOT NULL DEFAULT gamification_scores(),
 ALTER COLUMN scores SET DEFAULT gamification_scores();
UPDATE gamification_settings SET scores=gamification_scores() || scores
 WHERE NOT scores ?& ARRAY(SELECT jsonb_object_keys(gamification_scores()));

CREATE OR REPLACE FUNCTION gamification_award(
 event_key bigint, identity text, activity text, item text DEFAULT '', item_label text DEFAULT '',
 enabled_rooms text[] DEFAULT '{}'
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
 WHERE g.event_id=event_key AND g.enabled AND NOT e.archived AND NOT e.test_only FOR SHARE OF g;
 IF NOT FOUND THEN RETURN 0; END IF;
 IF activity<>'room' THEN
  total := (scores->>activity)::integer;
  IF coalesce(total,0)=0 THEN RETURN 0; END IF;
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
 ELSE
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
    WHERE completed AND (scores->>mission)::integer>0 ON CONFLICT DO NOTHING RETURNING points
  ) SELECT coalesce(sum(points),0) INTO mission_points FROM awarded;
  total := total+mission_points;
 END IF;
 RETURN total;
END;
$$;
SQL;
