-- REVIEW ONLY. Apply to fyp2_adaptive_dev only after explicit approval.
-- MariaDB 10.4.32 / InnoDB, after 001-004. No backfill or existing row changes.
-- DDL implicitly commits. Includes one append-only-content trigger.
CREATE TABLE recommendation_assessments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    reference_workout_id BIGINT UNSIGNED NOT NULL,
    reference_revision INT UNSIGNED NOT NULL,
    assessment_key CHAR(64) COLLATE utf8mb4_bin NOT NULL,
    request_hash CHAR(64) COLLATE utf8mb4_bin NOT NULL,
    assessed_at DATETIME(6) NOT NULL,
    observed_at DATETIME(6) NOT NULL,
    policy_version VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    matched_rule VARCHAR(16) COLLATE utf8mb4_bin NOT NULL,
    direction VARCHAR(16) COLLATE utf8mb4_bin NOT NULL,
    experimental_status VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    affected_dimensions JSON NOT NULL,
    explanation TEXT NOT NULL,
    result_snapshot JSON NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assessment_retry (user_id, assessment_key),
    KEY ix_assessment_owner_time (user_id, assessed_at, id),
    KEY ix_assessment_reference_owner (reference_workout_id, user_id),
    CONSTRAINT fk_assessment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_assessment_reference FOREIGN KEY (reference_workout_id, user_id) REFERENCES workouts(id, user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_assessment_revision CHECK (reference_revision >= 1),
    CONSTRAINT ck_assessment_direction CHECK (direction IN ('Increase','Maintain','Reduce')),
    CONSTRAINT ck_assessment_status CHECK (experimental_status='demonstration_only'),
    CONSTRAINT ck_assessment_dimensions CHECK (JSON_TYPE(affected_dimensions)='ARRAY'),
    CONSTRAINT ck_assessment_snapshot CHECK (JSON_TYPE(result_snapshot)='OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER recommendation_assessments_no_update
BEFORE UPDATE ON recommendation_assessments FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Assessment history is immutable. Create a new assessment instead';
