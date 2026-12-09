<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\UserRepository;
use CourierFlow\Support\LogisticsException;

/**
 * Handles user registration, password verification, and PHP session lifecycle.
 */
final class AuthService {
    private const SELF_REGISTER_ROLES = ['client', 'courier', 'staff'];
    private const ROLE_REDIRECTS = [
        'client' => 'client.html',
        'courier' => 'courier.html',
        'staff' => 'staff.html',
        'admin' => 'admin.html',
    ];

    public function __construct(private UserRepository $users) {}

    /**
     * Registers a new client, courier, or staff account with a securely hashed password.
     * Clients are approved immediately; couriers and staff start in Pending status.
     */
    public function register(array $in): array {
        $name = trim((string)($in['name'] ?? ''));
        $username = trim((string)($in['username'] ?? ''));
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $phone = trim((string)($in['phone'] ?? ''));
        $nif = trim((string)($in['nif'] ?? ''));
        $role = strtolower(trim((string)($in['role'] ?? '')));
        $password = (string)($in['password'] ?? '');
        $confirm = array_key_exists('confirm_password', $in) ? (string)$in['confirm_password'] : null;

        if ($name === '' || mb_strlen($name) > 80) {
            throw LogisticsException::invalid('Enter a full name (max 80 characters).', ['field' => 'name']);
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            throw LogisticsException::invalid('Username must be 3-50 characters (letters, digits, dots, dashes, or underscores).', ['field' => 'username']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
            throw LogisticsException::invalid('Please enter a valid email address.', ['field' => 'email']);
        }
        if ($phone !== '' && !preg_match('/^[+0-9() .-]{5,30}$/', $phone)) {
            throw LogisticsException::invalid('Please enter a valid phone number.', ['field' => 'phone']);
        }
        if ($nif !== '' && !preg_match('/^\d{9}$/', $nif)) {
            throw LogisticsException::invalid('NIF must contain 9 digits.', ['field' => 'nif']);
        }
        if (!in_array($role, self::SELF_REGISTER_ROLES, true)) {
            throw LogisticsException::invalid('Please select a valid account type (client, courier, or staff).', ['field' => 'role']);
        }
        if (strlen($password) < 6 || strlen($password) > 128) {
            throw LogisticsException::invalid('Password must be between 6 and 128 characters.', ['field' => 'password']);
        }
        if ($confirm !== null && $password !== $confirm) {
            throw LogisticsException::invalid('Passwords do not match.', ['field' => 'confirm_password']);
        }

        if ($this->users->isTaken('email', $email)) {
            throw LogisticsException::conflict('This email address is already registered.', ['field' => 'email']);
        }
        if ($this->users->isTaken('username', $username)) {
            throw LogisticsException::conflict('This username is already taken.', ['field' => 'username']);
        }

        $approvalStatus = $role === 'client' ? 'Approved' : 'Pending';
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $id = $this->users->create([
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'phone' => $phone !== '' ? $phone : null,
            'nif' => $nif !== '' ? $nif : null,
            'role' => $role,
            'approval_status' => $approvalStatus,
        ]);

        $created = $this->users->findById($id) ?? throw LogisticsException::notFound('User');

        $message = match ($role) {
            'courier' => 'Courier account created! Your account is pending Staff approval before login.',
            'staff' => 'Staff account created! Your account is pending Admin approval before login.',
            default => 'Account created successfully! Please log in.',
        };

        return [
            'user' => AccountService::view($created),
            'message' => $message,
        ];
    }

    /**
     * Authenticates a user by email and password and creates a PHP session.
     */
    public function login(array $in): array {
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $password = (string)($in['password'] ?? '');

        if ($email === '' || $password === '') {
            throw LogisticsException::invalid('Email and password are required.');
        }

        $authUser = $this->users->findForAuthentication($email);
        if (!$authUser || !password_verify($password, (string)$authUser['password_hash'])) {
            throw new LogisticsException('Incorrect email or password.', 401);
        }

        $role = (string)$authUser['role'];
        $status = (string)$authUser['approval_status'];

        if ($status === 'Rejected') {
            $approver = $role === 'staff' ? 'Admin' : 'Staff';
            $label = ucfirst($role);
            throw LogisticsException::forbidden("Your {$label} account registration was rejected by {$approver}.");
        }
        if ($status === 'Pending') {
            $approver = $role === 'staff' ? 'Admin' : 'Staff';
            $label = ucfirst($role);
            throw LogisticsException::forbidden("Your {$label} account is pending {$approver} approval.");
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int)$authUser['id'];

        $fullUser = $this->users->findById((int)$authUser['id']) ?? $authUser;

        return [
            'user' => AccountService::view($fullUser),
            'redirect' => self::ROLE_REDIRECTS[$role] ?? 'index.html',
        ];
    }

    /**
     * Destroys the active PHP session and expires the session cookie.
     */
    public function logout(): array {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            if (ini_get('session.use_cookies') && !headers_sent()) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    [
                        'expires' => time() - 42000,
                        'path' => $params['path'] ?: '/',
                        'domain' => $params['domain'] ?: '',
                        'secure' => (bool)$params['secure'],
                        'httponly' => (bool)$params['httponly'],
                        'samesite' => $params['samesite'] ?: 'Lax',
                    ]
                );
            }
            session_destroy();
        }

        return ['logged_out' => true];
    }

    /**
     * Returns the current session status without raising a 401 error for guests.
     */
    public function session(?array $sessionUser): array {
        if (!$sessionUser) {
            return ['authenticated' => false, 'user' => null];
        }
        $fullUser = $this->users->findById((int)$sessionUser['id']);
        if (!$fullUser) {
            return ['authenticated' => false, 'user' => null];
        }
        return [
            'authenticated' => true,
            'user' => AccountService::view($fullUser),
            'redirect' => self::ROLE_REDIRECTS[$fullUser['role']] ?? 'index.html',
        ];
    }
}
