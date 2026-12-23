-- DEC-017: additive draft/measurement metadata; no source dataset changes.
-- Apply once after 002 using database/recording_local.php.
ALTER TABLE workouts
    ADD intensity_rated_at DATETIME(6) NULL,
    ADD intensity_method_version VARCHAR(64) NULL,
    ADD create_request_id CHAR(36) COLLATE utf8mb4_bin NULL,
    ADD create_request_hash CHAR(64) COLLATE utf8mb4_bin NULL,
    ADD UNIQUE KEY uq_workout_create_request (user_id, create_request_id),
    ADD CONSTRAINT ck_workout_intensity_choice CHECK (exercise_intensity IS NULL OR BINARY exercise_intensity IN ('Low','Medium','High'));
ALTER TABLE condition_assessments
    MODIFY stress_level TINYINT UNSIGNED NULL,
    ADD assessment_status VARCHAR(16) COLLATE utf8mb4_bin NOT NULL DEFAULT 'draft',
    ADD stress_observed_at DATETIME(6) NULL,
    ADD stress_method_version VARCHAR(64) NULL,
    ADD finalized_at DATETIME(6) NULL,
    ADD create_request_id CHAR(36) COLLATE utf8mb4_bin NULL,
    ADD create_request_hash CHAR(64) COLLATE utf8mb4_bin NULL,
    ADD UNIQUE KEY uq_condition_create_request (user_id, create_request_id),
    ADD CONSTRAINT ck_condition_stress CHECK (stress_level IS NULL OR stress_level BETWEEN 1 AND 10),
    ADD CONSTRAINT ck_condition_status CHECK (assessment_status IN ('draft','recorded')),
    ADD CONSTRAINT ck_condition_finalized CHECK (
        (assessment_status='draft' AND finalized_at IS NULL AND stress_observed_at IS NULL AND stress_method_version IS NULL)
        OR (assessment_status='recorded' AND finalized_at IS NOT NULL)
    );
