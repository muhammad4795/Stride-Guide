-- Owner approved and applied locally 2026-11-11. Do not rerun on that database.
-- Retained reviewed filename. Not included in setup_local.php.
-- Target XAMPP MariaDB 10.4.32, after 001-003. No existing rows changed.
-- DDL implicitly commits. Review docs/POLAR_BACKEND_HANDOFF.md before approval.
CREATE TABLE polar_connections (
    user_id BIGINT UNSIGNED NOT NULL,
    polar_user_id VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    token_ciphertext TEXT NULL,
    connection_status VARCHAR(20) COLLATE utf8mb4_bin NOT NULL,
    connected_at DATETIME(6) NOT NULL,
    last_import_at DATETIME(6) NULL,
    next_import_at DATETIME(6) NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_polar_account (polar_user_id),
    UNIQUE KEY uq_polar_owner_account (user_id, polar_user_id),
    CONSTRAINT fk_polar_owner FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_polar_connection_status CHECK (connection_status IN ('connected','disconnected','reauthorize')),
    CONSTRAINT ck_polar_token_state CHECK (
        (connection_status='connected' AND token_ciphertext IS NOT NULL)
        OR (connection_status IN ('disconnected','reauthorize') AND token_ciphertext IS NULL)
    ),
    CONSTRAINT ck_polar_revision CHECK (revision >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE polar_imports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    polar_user_id VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    exercise_id VARCHAR(128) COLLATE utf8mb4_bin NOT NULL,
    workout_id BIGINT UNSIGNED NOT NULL,
    imported_at DATETIME(6) NOT NULL,
    mapping_version VARCHAR(32) NOT NULL,
    original_sport_type VARCHAR(64) NULL,
    original_started_at DATETIME(6) NULL,
    original_duration_seconds DECIMAL(12,3) NULL,
    original_average_heart_rate_bpm DECIMAL(8,3) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_polar_exercise (polar_user_id, exercise_id),
    UNIQUE KEY uq_polar_workout (workout_id),
    KEY ix_polar_import_owner (user_id, imported_at),
    KEY ix_polar_owned_workout (workout_id, user_id),
    CONSTRAINT fk_polar_import_connection FOREIGN KEY (user_id, polar_user_id)
        REFERENCES polar_connections(user_id, polar_user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_polar_import_workout FOREIGN KEY (workout_id, user_id)
        REFERENCES workouts(id, user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
