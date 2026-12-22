<?php
// Isolated functional tests: no production database, network, tokens or passwords.
require __DIR__ . '/../webapp/includes/native_oidc.php';
final class FakeStatement {
    public function __construct(private string $sql) {}
    public function execute(array $args): void {}
    public function fetchAll(): array { return $GLOBALS['identities']; }
    public function fetch(): array|false { return $GLOBALS['profile']; }
}
final class FakeDB {
    public function prepare(string $sql): FakeStatement { return new FakeStatement($sql); }
}
function get_db(): FakeDB { return new FakeDB(); }
function find_active_user_by_username(string $name): array|false { return false; }
function auth_setting(string $name, string $default = ''): string { return $default; }
function upsert_external_user(string $provider, string $external, array $profile, string $role): array {
    $GLOBALS['created'] = [$provider, $external, $profile, $role];
    return ['id' => 999, 'is_admin' => 0];
}
function check(bool $value): void { if (!$value) throw new RuntimeException('Check failed'); }
$issuer = 'https://identity.example/realms/test';
$identities = [['id' => 12, 'attivo' => 1, 'is_admin' => 1, 'username' => 'kept']];
$created = null;
check(native_oidc_user($issuer, 'subject', ['preferred_username' => 'another-account']) === $identities[0]);
check($created === null); // Existing profile and admin role untouched.
$identities[0]['attivo'] = 0;
try { native_oidc_user($issuer, 'subject', []); throw new LogicException('Disabled profile accepted'); }
catch (RuntimeException $e) { check($e->getMessage() === 'Identity unavailable'); }
$identities = [];
check(native_oidc_user($issuer, 'new-subject', ['email' => 'same@example.test'])['is_admin'] === 0);
check($created[1] === $issuer . '|new-subject' && str_starts_with($created[2]['username'], 'kc_') && $created[3] === 'utente');
$_SESSION = ['user_id' => 12, 'is_admin' => true];
$profile = ['attivo' => 1, 'is_admin' => 0];
refresh_authenticated_profile(); check($_SESSION['is_admin'] === false);
$profile['attivo'] = 0;
refresh_authenticated_profile(); check(!isset($_SESSION['user_id'], $_SESSION['is_admin']));
$_SESSION = [];
check(native_oidc_callback('code', 'state')['ok'] === false);
$_SESSION = ['openid_connect_state' => 'expected', 'native_oidc_started' => time()];
check(native_oidc_callback('code', 'other')['ok'] === false);
$_SESSION = ['openid_connect_state' => 'expected', 'native_oidc_started' => time() - 601];
check(native_oidc_callback('code', 'expected')['ok'] === false);
echo "Native OIDC identity/session/callback tests passed\n";

