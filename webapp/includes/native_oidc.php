<?php
/** Native OIDC transport. Configuration remains in Gestione / Autenticazione. */
function native_oidc_client(): \Jumbojett\OpenIDConnectClient {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    require_once is_file($autoload) ? $autoload : '/opt/requisiti-deps/vendor/autoload.php';
    $issuer = rtrim(auth_setting('oidc_issuer'), '/');
    $redirect = oidc_redirect_uri();
    if (!auth_setting_bool('oidc_enabled') || !str_starts_with($issuer, 'https://')
        || !str_starts_with($redirect, 'https://') || auth_setting('oidc_client_id') === '') {
        throw new RuntimeException('OIDC unavailable');
    }
    $client = new \Jumbojett\OpenIDConnectClient($issuer, auth_setting('oidc_client_id'), auth_setting('oidc_client_secret'));
    $client->setRedirectURL($redirect);
    $client->setCodeChallengeMethod('S256');
    $client->setTimeout(15);
    $client->addScope(array_values(array_unique(array_merge(['openid'], preg_split('/\s+/', trim(auth_setting('oidc_scope', 'openid profile email')))))));
    return $client;
}

/** Refresh local authorization, including disabled accounts and revoked admin. */
function refresh_authenticated_profile(): void {
    $id = (int)($_SESSION['user_id'] ?? 0);
    if ($id <= 0) return;
    $s = get_db()->prepare('SELECT attivo,is_admin FROM utenti WHERE id=?');
    $s->execute([$id]);
    $user = $s->fetch();
    if (!$user || !(int)$user['attivo']) {
        unset($_SESSION['user_id'], $_SESSION['is_admin']);
        return;
    }
    $_SESSION['is_admin'] = (int)$user['is_admin'] === 1;
}

/** Never attach an existing account by username/email or revive disabled identities. */
function native_oidc_user(string $issuer, string $subject, array $claims): array {
    if ($subject === '' || strlen($subject) > 255) throw new RuntimeException('Invalid identity');
    $external = rtrim($issuer, '/') . '|' . $subject;
    $db = get_db();
    $s = $db->prepare('SELECT * FROM utenti WHERE auth_provider=? AND external_id=?');
    $s->execute(['oidc', $external]);
    $users = $s->fetchAll();
    if (count($users) > 1 || ($users && !(int)$users[0]['attivo'])) throw new RuntimeException('Identity unavailable');
    // Keep existing identifiers and role assignments intact during migration.
    if ($users) return $users[0];
    $username = 'kc_' . substr(hash('sha256', $external), 0, 40);
    if (find_active_user_by_username($username)) throw new RuntimeException('Identity collision');
    return upsert_external_user('oidc', $external, [
        'username' => $username,
        'email' => (string)($claims['email'] ?? ''),
        'nome' => (string)($claims['given_name'] ?? $claims['preferred_username'] ?? ''),
        'cognome' => (string)($claims['family_name'] ?? ''),
    ], auth_setting('oidc_default_role', 'utente'));
}

function native_oidc_start(): never {
    try {
        $client = native_oidc_client();
        $_SESSION['native_oidc_started'] = time();
        // The start endpoint must never process callback parameters.
        unset($_REQUEST['code'], $_REQUEST['state'], $_REQUEST['error'], $_REQUEST['id_token']);
        $client->authenticate();
    } catch (Throwable $e) {
        flash('error', 'Accesso non disponibile. Riprova.');
    }
    redirect(APP_BASE_URL . '/login.php');
}

function native_oidc_callback(string $code, string $state): array {
    $failure = ['ok' => false, 'message' => 'Accesso non riuscito. Riprova.'];
    $expected = (string)($_SESSION['openid_connect_state'] ?? '');
    $started = (int)($_SESSION['native_oidc_started'] ?? 0);
    if ($code === '' || $state === '' || $expected === '' || !hash_equals($expected, $state)
        || $started < time() - 600 || $started > time() || isset($_GET['error'])) return $failure;
    try {
        $client = native_oidc_client();
        $_REQUEST['code'] = $code;
        $_REQUEST['state'] = $state;
        if (!$client->authenticate()) return $failure;
        $claims = (array)$client->getVerifiedClaims();
        $issuer = rtrim(auth_setting('oidc_issuer'), '/');
        if (($claims['iss'] ?? '') !== $issuer) return $failure;
        $user = native_oidc_user($issuer, (string)($claims['sub'] ?? ''), $claims);
        secure_login_session();
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['is_admin'] = (int)$user['is_admin'] === 1;
        touch_user_login((int)$user['id']);
        return ['ok' => true, 'message' => 'Accesso effettuato.'];
    } catch (Throwable $e) {
        // Do not log exceptions containing authorization codes, tokens or secrets.
        return $failure;
    } finally {
        unset($_SESSION['native_oidc_started'], $_SESSION['openid_connect_state'], $_SESSION['openid_connect_nonce'], $_SESSION['openid_connect_code_verifier']);
    }
}
