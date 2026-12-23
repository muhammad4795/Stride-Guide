<?php
declare(strict_types=1);
require_once __DIR__.'/ProfileInput.php';

final class AuthInput
{
    public static function validate(array $body, bool $register): array
    {
        $allowed = $register ? ['email', 'password', 'display_name', 'timezone','age'] : ['email', 'password'];
        $errors = [];
        if (array_diff(array_keys($body), $allowed)) $errors['body'] = 'Unexpected fields.';
        $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[^\x21-\x7E]/', $email)) {
            $errors['email'] = 'Enter a valid ASCII email address of at most 254 characters.';
        }
        $password = $body['password'] ?? null;
        if (!is_string($password) || str_contains($password, "\0") || strlen($password) > 72 || strlen($password) < ($register ? 12 : 1)) {
            $errors['password'] = $register ? 'Use 12–72 bytes; no null characters.' : 'Enter a valid password.';
        }
        $name = $body['display_name'] ?? '';
        $timezone = $body['timezone'] ?? 'Asia/Kuala_Lumpur';
        if ($register) {
            try{$name=ProfileInput::displayName($name);}catch(ApiError $e){$errors+=$e->fields;}
            if (!is_string($timezone) || !in_array($timezone, timezone_identifiers_list(), true)) $errors['timezone'] = 'Choose an IANA timezone.';
        }
        if ($errors) throw new ApiError(422, 'validation_failed', 'Check the supplied fields.', $errors);
        return ['email' => $email, 'password' => $password, 'display_name' => trim($name), 'timezone' => $timezone,'age'=>$register?ProfileInput::age($body['age']??null):null];
    }
}
