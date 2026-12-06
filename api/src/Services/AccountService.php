<?php
declare(strict_types=1);
namespace CourierFlow\Services;

use CourierFlow\Repositories\UserRepository;
use CourierFlow\Support\LogisticsException;

/** The logged-in user's own profile ("Personal information" and the name in the page header). */
final class AccountService {
    public function __construct(private UserRepository $users) {}

    public function me(int $userId): array {
        $user = $this->users->findById($userId) ?? throw LogisticsException::notFound('User');
        return self::view($user);
    }

    public function updateMe(int $userId, array $in): array {
        $this->users->updateProfile($userId, self::validateProfile($this->users, $in, $userId));
        return $this->me($userId);
    }

    /** Shared validation for a profile (own profile or a staff member edited by the admin). */
    public static function validateProfile(UserRepository $users, array $in, ?int $userId): array {
        $p = [];
        foreach (['name', 'username', 'email', 'phone', 'nif', 'department'] as $field) $p[$field] = trim((string)($in[$field] ?? ''));
        if ($p['name'] === '' || mb_strlen($p['name']) > 80) throw LogisticsException::invalid('Enter a full name (max 80 characters)');
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $p['username'])) throw LogisticsException::invalid('Username: 3-50 letters, digits, dots, dashes or underscores');
        if (!filter_var($p['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($p['email']) > 120) throw LogisticsException::invalid('Enter a valid e-mail address');
        if ($p['phone'] !== '' && !preg_match('/^[+0-9() .-]{5,30}$/', $p['phone'])) throw LogisticsException::invalid('Enter a valid phone number');
        if (mb_strlen($p['nif']) > 20 || mb_strlen($p['department']) > 80) throw LogisticsException::invalid('NIF max 20 and department max 80 characters');
        if ($users->isTaken('email', strtolower($p['email']), $userId)) throw LogisticsException::conflict('This e-mail address is already used by another account');
        if ($users->isTaken('username', $p['username'], $userId)) throw LogisticsException::conflict('This username is already taken');
        foreach (['phone', 'nif', 'department'] as $optional) if ($p[$optional] === '') $p[$optional] = null;
        return $p;
    }

    public static function view(array $u): array {
        return [
            'id' => (int)$u['id'], 'name' => $u['name'], 'username' => $u['username'], 'email' => $u['email'],
            'phone' => $u['phone'], 'nif' => $u['nif'], 'department' => $u['department'] ?? null,
            'role' => $u['role'], 'approval_status' => $u['approval_status'], 'created_at' => $u['created_at'] ?? null,
        ];
    }
}
