-- Core migration. Target: XAMPP MariaDB 10.4.32, InnoDB, strict mode, UTC.
-- JSON is MariaDB's validated LONGTEXT alias. Select an EMPTY database.
-- Run once; intentionally no IF NOT EXISTS, DROP, CREATE DATABASE or seed data.
-- DDL implicitly commits: these four CREATEs are not one rollbackable transaction.
-- See docs/BACKEND_DATABASE_FOUNDATION.md before application.

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) COLLATE utf8mb4_bin NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
    account_status VARCHAR(16) COLLATE utf8mb4_bin NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    CONSTRAINT ck_users_status CHECK (account_status IN ('active', 'disabled')),
    CONSTRAINT ck_users_email CHECK (CHAR_LENGTH(TRIM(email)) > 0),
    CONSTRAINT ck_users_name CHECK (CHAR_LENGTH(TRIM(display_name)) > 0),
    CONSTRAINT ck_users_hash CHECK (CHAR_LENGTH(password_hash) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE workouts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    source VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    sport_type VARCHAR(64) NULL,
    started_at_utc DATETIME(6) NULL,
    original_utc_offset_minutes SMALLINT NULL,
    duration_seconds DECIMAL(12,3) NULL,
    average_heart_rate_bpm DECIMAL(8,3) NULL,
    exercise_intensity VARCHAR(100) NULL,
    measurement_context JSON NOT NULL,
    review_status VARCHAR(16) COLLATE utf8mb4_bin NOT NULL DEFAULT 'pending',
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    confirmed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_workouts_owner (id, user_id),
    KEY ix_workouts_owner_time (user_id, started_at_utc, id),
    KEY ix_workouts_owner_review (user_id, review_status, created_at, id),
    CONSTRAINT fk_workouts_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_workouts_source CHECK (CHAR_LENGTH(TRIM(source)) > 0),
    CONSTRAINT ck_workouts_revision CHECK (revision >= 1),
    CONSTRAINT ck_workouts_status CHECK (review_status IN ('pending', 'confirmed', 'rejected')),
    CONSTRAINT ck_workouts_confirmation CHECK (
        (review_status = 'confirmed' AND confirmed_at IS NOT NULL)
        OR (review_status IN ('pending', 'rejected') AND confirmed_at IS NULL)
    ),
    CONSTRAINT ck_workouts_context CHECK (JSON_TYPE(measurement_context) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE condition_assessments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    sleep_hours DECIMAL(8,3) NULL,
    stress_level DECIMAL(10,3) NULL,
    measurement_context JSON NOT NULL,
    recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_assessments_owner (id, user_id),
    KEY ix_assessments_owner_recorded (user_id, recorded_at, id),
    CONSTRAINT fk_assessments_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_assessments_revision CHECK (revision >= 1),
    CONSTRAINT ck_assessments_context CHECK (JSON_TYPE(measurement_context) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE workout_review_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    workout_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    workout_revision INT UNSIGNED NOT NULL,
    previous_status VARCHAR(16) COLLATE utf8mb4_bin NOT NULL,
    new_status VARCHAR(16) COLLATE utf8mb4_bin NOT NULL,
    reason VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_review_revision (workout_id, workout_revision),
    KEY ix_reviews_owner_workout (workout_id, user_id),
    KEY ix_reviews_owner_time (user_id, created_at, id),
    CONSTRAINT fk_reviews_owned_workout FOREIGN KEY (workout_id, user_id)
        REFERENCES workouts (id, user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_reviews_revision CHECK (workout_revision >= 2),
    CONSTRAINT ck_reviews_transition CHECK (
        (previous_status = 'pending' AND new_status IN ('confirmed', 'rejected'))
        OR (previous_status IN ('confirmed', 'rejected') AND new_status = 'pending')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
