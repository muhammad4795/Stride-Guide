<?php
declare(strict_types=1);

final class AuthController
{
    public function __construct(private Users $users) {}
    public function register(array $body): never
    {
        if (isset($_SESSION['user_id'])) throw new ApiError(409, 'already_authenticated', 'Log out before registering.');
        $user = $this->users->create(AuthInput::validate($body, true));
        AppSession::authenticate((string)$user['id']);
        respond(201, ['data' => ['user' => Users::publicData($user), 'csrf_token' => $_SESSION['csrf_token']]]);
    }
    public function login(array $body): never
    {
        if (isset($_SESSION['user_id'])) throw new ApiError(409, 'already_authenticated', 'Log out before changing accounts.');
        $input = AuthInput::validate($body, false);
        $user = $this->users->byEmail($input['email']);
        // Fixed valid dummy hash avoids skipping expensive verification for unknown users.
        $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid = password_verify($input['password'], $hash);
        if (!$user || !$valid || $user['account_status'] !== 'active') throw new ApiError(401, 'invalid_credentials', 'Email or password is incorrect.');
        AppSession::authenticate((string)$user['id']);
        respond(200, ['data' => ['user' => Users::publicData($user), 'csrf_token' => $_SESSION['csrf_token']]]);
    }
    public function me(): never
    {
        $user = isset($_SESSION['user_id']) ? $this->users->byId((string)$_SESSION['user_id']) : null;
        if (!$user || $user['account_status'] !== 'active') {
            if (isset($_SESSION['user_id'])) AppSession::reset();
            throw new ApiError(401, 'unauthenticated', 'Sign in to continue.');
        }
        respond(200, ['data' => ['user' => Users::publicData($user)]]);
    }
}
