-- DEC-015: apply ONLY after 001, to the empty project database.
-- Run through database/simplify_local.php, which verifies target and zero rows.
-- Existing UTC DATETIME values would require conversion: never run on populated tables.
-- DDL implicitly commits; no automatic rollback. Original structure remains in 001.
DROP TABLE workout_review_events;
ALTER TABLE workouts
    DROP CONSTRAINT ck_workouts_context,
    DROP COLUMN measurement_context,
    DROP COLUMN original_utc_offset_minutes,
    CHANGE COLUMN started_at_utc started_at DATETIME(6) NULL;
ALTER TABLE condition_assessments
    DROP CONSTRAINT ck_assessments_context,
    DROP COLUMN measurement_context;
ALTER TABLE users ALTER COLUMN timezone SET DEFAULT 'Asia/Kuala_Lumpur';
