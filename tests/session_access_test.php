<?php
declare(strict_types=1);

/**
 * Rejoue les scénarios d'accès sur une copie temporaire de l'application, avec
 * une base neuve : ni la base ni les fichiers de l'installation ne sont ouverts.
 */
$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/sdp-test-' . bin2hex(random_bytes(6));
$password = 'Ancien-mot-de-passe-2026!';
$newPassword = 'Nouveau-mot-de-passe-2027!';

function copy_tree(string $from, string $to): void
{
    mkdir($to, 0700, true);
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        is_dir("$from/$name") ? copy_tree("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
    }
}

function remove_tree(string $path): void
{
    foreach (scandir($path) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        is_dir("$path/$name") ? remove_tree("$path/$name") : unlink("$path/$name");
    }
    rmdir($path);
}

/** @return array{0: int, 1: string} */
function http(string $jar, string $path, ?array $post = null): array
{
    $curl = curl_init($GLOBALS['base'] . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROXY => '',
    ]);
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    unset($curl);

    return [$status, $body];
}

function submit(string $jar, string $path, array $fields): array
{
    preg_match('/name="csrf_token" value="([^"]+)"/', http($jar, $path)[1], $match);

    return http($jar, $path, $fields + ['csrf_token' => $match[1] ?? '']);
}

function login(string $jar, string $user, string $password): void
{
    submit($jar, '/public/login.php', ['identifier' => $user, 'password' => $password]);
}

$server = null;
$tests = [];

try {
    foreach (['admin', 'api', 'includes', 'public', 'templates'] as $directory) {
        copy_tree("$root/$directory", "$work/$directory");
    }
    mkdir("$work/database");
    mkdir("$work/uploads/attachments", 0700, true);
    copy("$root/router.php", "$work/router.php");
    file_put_contents("$work/uploads/attachments/secret.txt", 'contenu-secret');

    $pdo = new PDO("sqlite:$work/database/app.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec((string)file_get_contents("$root/database/schema.sqlite.sql"));
    $insert = $pdo->prepare(
        "INSERT INTO users (username, email, password_hash, admin_visible_password, display_name, role, is_active, email_verified_at, charter_accepted_at, created_at)
         VALUES (?, ?, ?, 'en-clair', ?, ?, 1, '2026-01-01', '2026-01-01', '2026-01-01')"
    );
    foreach ([['chef', 'admin'], ['alice', 'user'], ['bruno', 'user']] as [$name, $role]) {
        $insert->execute([$name, "$name@example.test", password_hash($password, PASSWORD_DEFAULT), $name, $role]);
    }
    $pdo->exec("INSERT INTO attachments (user_id, filename, original_name, mime_type, size, path, created_at)
                VALUES (2, 'secret.txt', 'secret.txt', 'text/plain', 14, 'uploads/attachments/secret.txt', '2026-01-01')");

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string)stream_socket_get_name($socket, false);
    fclose($socket);
    $base = "http://$address";
    $log = ['file', "$work/server.log", 'a'];
    $server = proc_open([PHP_BINARY, '-S', $address, 'router.php'], [['file', '/dev/null', 'r'], $log, $log], $pipes, $work);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', (int)substr(strrchr($address, ':'), 1)); $i++) {
        usleep(100_000);
    }

    [$alice, $alice2, $bruno, $guest] = ["$work/a", "$work/a2", "$work/b", "$work/g"];
    login($alice, 'alice', $password);
    login($alice2, 'alice', $password);
    login($bruno, 'bruno', $password);

    $file = '/public/file.php?id=1';
    $tests['Le propriétaire lit son fichier'] = http($alice, $file) === [200, 'contenu-secret'];
    $pdo->exec("INSERT INTO articles (author_id, title, slug, content, visibility, status, created_at)
                VALUES (2, 'Prive', 'prive', 'Texte prive', 'private', 'published', '2026-01-01')");
    $pdo->exec("INSERT INTO groups (name, slug, created_by, visibility, created_at) VALUES ('Ferme', 'ferme', 2, 'private', '2026-01-01')");
    foreach ([$file, '/public/article/prive', '/public/article/prive/modifier', '/public/groupe/ferme', '/admin/index.php'] as $path) {
        [$status, $html] = http($bruno, $path);
        $tests["Page 429 au lieu d’une interdiction : $path"] = $status === 429
            && str_contains($html, 'Pause café')
            && !str_contains($html, 'Texte prive');
    }
    $tests['Une interdiction ne bloque pas le membre'] = http($bruno, '/public/dashboard.php')[0] === 200;
    $guestResponse = http($guest, $file);
    $tests['Un visiteur est refusé'] = $guestResponse[0] === 302 && !str_contains($guestResponse[1], 'contenu-secret');

    // Photos de profil.
    mkdir("$work/uploads/avatars");
    file_put_contents("$work/uploads/avatars/a.gif", base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
    $pdo->exec("UPDATE users SET avatar = 'uploads/avatars/a.gif' WHERE id = 2");
    $pdo->exec("INSERT INTO articles (author_id, title, slug, content, visibility, status, created_at)
                VALUES (2, 'Public', 'public', 'Texte', 'public', 'published', '2026-01-01')");
    $avatar = '/public/avatar.php?user_id=2';
    $tests['Un membre voit une photo de profil'] = http($bruno, $avatar)[0] === 200;
    [$status, $html] = http($guest, $avatar);
    $tests['Un visiteur reçoit la page 429 à la place d’une photo'] = $status === 429 && str_contains($html, 'Pause café');
    http($guest, $avatar);
    http($guest, $avatar);
    $tests['Demander des photos ne bloque pas le visiteur'] = http($guest, '/public/about.php')[0] === 200;
    [$status, $html] = http($guest, '/public/publication/public');
    $tests['Un article public s’affiche sans photo au visiteur'] = $status === 200
        && str_contains($html, 'Texte')
        && !str_contains($html, 'avatar.php');
    $tests['Un membre voit la photo sur un article public'] = str_contains(http($bruno, '/public/publication/public')[1], 'avatar.php');

    // Liens des ressources.
    $resource = ['title' => 'Lien', 'resource_type' => 'law', 'url' => 'javascript://x/%0aalert(1)'];
    submit($bruno, '/public/resource_edit.php', $resource);
    $count = static fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM protection_resources')->fetchColumn();
    $tests['Un lien javascript: est refusé'] = $count() === 0;
    submit($bruno, '/public/resource_edit.php', ['url' => 'https://example.test/loi'] + $resource);
    $tests['Un lien https est accepté'] = $count() === 1;
    $tests['Un lien https est cliquable'] = str_contains(http($alice, '/public/resources.php?resource=1')[1], 'href="https://example.test/loi"');
    $pdo->exec("UPDATE protection_resources SET url = 'javascript://x/%0aalert(1)'");
    $page = http($alice, '/public/resources.php?resource=1')[1];
    $tests['Un ancien lien piégé n’est plus cliquable'] = str_contains($page, 'javascript://x/')
        && !str_contains($page, 'href="javascript:');

    // Adresse email.
    $email = static fn (): string => (string)$pdo->query('SELECT email FROM users WHERE id = 2')->fetchColumn();
    $profile = ['action' => 'profile', 'display_name' => 'Alice B', 'email' => 'pirate@example.test', 'bio' => ''];
    submit($alice, '/public/profile.php', $profile);
    $tests['Email inchangé sans mot de passe'] = $email() === 'alice@example.test';
    submit($alice, '/public/profile.php', ['current_password' => 'faux'] + $profile);
    $tests['Email inchangé avec un mauvais mot de passe'] = $email() === 'alice@example.test';
    submit($alice, '/public/profile.php', ['email' => 'alice@example.test'] + $profile);
    $tests['Le nom se modifie sans mot de passe'] = $pdo->query('SELECT display_name FROM users WHERE id = 2')->fetchColumn() === 'Alice B';
    submit($alice, '/public/profile.php', ['email' => 'alice2@example.test', 'current_password' => $password] + $profile);
    $tests['Email modifié avec le mot de passe'] = $email() === 'alice2@example.test';

    // Changement de mot de passe.
    $tests['Seconde session valide avant le changement'] = http($alice2, $file)[0] === 200;
    submit($alice, '/public/profile.php', [
        'email' => 'alice2@example.test',
        'current_password' => $password,
        'new_password' => $newPassword,
        'new_password_confirm' => $newPassword,
    ] + $profile);
    $tests['La session qui change le mot de passe reste ouverte'] = http($alice, $file)[0] === 200
        && http($alice, '/public/dashboard.php')[0] === 200;
    $tests['Les autres sessions sont fermées'] = http($alice2, $file)[0] === 302
        && http($alice2, '/public/dashboard.php')[0] === 302;
    $tests['La page de connexion reste accessible ensuite'] = http($alice2, '/public/login.php')[0] === 200;
    login($alice2, 'alice', $newPassword);
    $tests['Reconnexion avec le nouveau mot de passe'] = http($alice2, $file)[0] === 200;

    // Administration.
    $chef = "$work/c";
    login($chef, 'chef', $password);
    $tests['Administration des comptes accessible'] = http($chef, '/admin/users.php?edit_id=2')[0] === 200;

    // Limite des tentatives de connexion : 5 par compte ou par IP.
    $pdo->exec('DELETE FROM auth_attempts');
    $try = static fn (string $user, string $secret, string $page = 'login'): int => submit(
        "$work/essai-" . bin2hex(random_bytes(4)),
        "/public/$page.php",
        ['identifier' => $user, 'password' => $secret]
    )[0];
    for ($i = 0; $i < 5; $i++) {
        $try('chef', 'mauvais', $i % 2 ? 'messenger_login' : 'login');
    }
    $tests['Compte bloqué après 5 échecs, sur les deux pages'] = $try('chef', $password) === 429
        && $try('chef', $password, 'messenger_login') === 429;
    $tests['IP bloquée après 5 échecs, même pour un autre compte'] = $try('bruno', $password) === 429;

    // Compte désactivé.
    $pdo->exec('UPDATE users SET is_active = 0 WHERE id = 2');
    $response = http($alice, $file);
    $tests['Un compte désactivé ne lit plus les fichiers'] = $response[0] === 302
        && !str_contains($response[1], 'contenu-secret');

    $tests['Un compte désactivé ne voit plus les photos'] = http($alice, '/public/avatar.php?user_id=2')[0] === 429;

    // Migration.
    $pdo->exec((string)file_get_contents("$root/database/migrations/025_purge_visible_passwords.sql"));
    $tests['La migration efface les mots de passe en clair'] = (int)$pdo->query(
        "SELECT COUNT(*) FROM users WHERE admin_visible_password IS NOT NULL OR password_hash = ''"
    )->fetchColumn() === 0;

    $tests['Aucune erreur PHP fatale'] = !preg_match('/PHP (Fatal|Parse|Warning)/', (string)file_get_contents("$work/server.log"));
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_dir($work)) {
        remove_tree($work);
    }
}

$failures = 0;
foreach ($tests as $name => $passed) {
    if (!$passed) {
        $failures++;
        fwrite(STDERR, $name . " : échec\n");
    }
}

if ($failures > 0) {
    exit(1);
}

echo count($tests) . " tests d’accès et de sessions réussis.\n";
