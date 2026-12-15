<?php
// Only these sections may be delegated. An empty list denies access.
function panelSections(string $role): array {
    return match ($role) {
        'admin' => ['*'],
        'optician' => ['appointments', 'prescriptions'],
        'staff' => ['orders', 'inventory', 'messages'],
        default => []
    };
}

function panelAllows(string $role, string $section): bool {
    $sections = panelSections($role);
    return in_array('*', $sections, true) || in_array($section, $sections, true);
}

function activeRole(PDO $pdo): string {
    $q = $pdo->prepare("SELECT r.code FROM users u JOIN roles r ON r.id=u.role_id
                        WHERE u.id=? AND u.status='active'");
    $q->execute([$_SESSION['user_id'] ?? null]);
    return (string)$q->fetchColumn();
}

function requirePanelAction(PDO $pdo, string $section, array $input): void {
    $token = $_SESSION['admin_token'] ?? '';
    if (!$token || !is_string($input['panel_token'] ?? null)
        || !hash_equals($token, $input['panel_token'])
        || !panelAllows(activeRole($pdo), $section)) {
        throw new CartException('Access denied. Reopen the panel and try again.', 403);
    }
}

function customerByEmail(PDO $pdo, string $email): ?string {
    $q = $pdo->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                        WHERE u.email=? AND u.status='active' AND r.code='customer'");
    $q->execute([trim($email)]);
    return $q->fetchColumn() ?: null;
}
