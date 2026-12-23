-- REVIEW ONLY: apply to the actual database only after owner approval.
-- MariaDB 10.4.32 / InnoDB. Existing users receive NULL, with no age inference.
-- 0-130 is a technical input range, never a medical or recommendation gate.
ALTER TABLE users
    ADD COLUMN age SMALLINT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN age_confirmed_at DATETIME(6) NULL DEFAULT NULL,
    ADD CONSTRAINT ck_users_profile_age CHECK (age IS NULL OR age BETWEEN 0 AND 130),
    ADD CONSTRAINT ck_users_profile_age_confirmation CHECK (
        (age IS NULL AND age_confirmed_at IS NULL)
        OR (age IS NOT NULL AND age_confirmed_at IS NOT NULL)
    );
