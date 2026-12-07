<?php

/**
 * Prepares PostgreSQL for the dev scripts, from the portal's .env alone.
 *
 * With DB_CONNECTION=pgsql it creates the database when it is missing, enables
 * pgvector, and writes the engine's DATABASE_URL to match, so the two services
 * cannot end up on different databases. On SQLite it does nothing.
 *
 * Run by start-dev.ps1 and start-dev.sh, after composer install.
 */

require __DIR__ . '/admin-laravel/vendor/autoload.php';

function stop(string $message): never
{
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(1);
}

$portal = Dotenv\Dotenv::parse(file_get_contents(__DIR__ . '/admin-laravel/.env'));

if (($portal['DB_CONNECTION'] ?? 'sqlite') !== 'pgsql') {
    exit(0);
}
if (!extension_loaded('pdo_pgsql')) {
    stop('PHP has no pdo_pgsql extension. Enable extension=pdo_pgsql in ' . (php_ini_loaded_file() ?: 'php.ini') . '.');
}

// ?: because a blank line in .env means the default, not an empty host.
$host = ($portal['DB_HOST'] ?? '') ?: '127.0.0.1';
$port = ($portal['DB_PORT'] ?? '') ?: '5432';
$name = ($portal['DB_DATABASE'] ?? '') ?: 'chatbot_hub';
$user = ($portal['DB_USERNAME'] ?? '') ?: 'postgres';
$password = $portal['DB_PASSWORD'] ?? '';

$connect = fn (string $database) => new PDO(
    "pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", $user, $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// The database itself first: a user who may not list or create databases can
// still use one that was made for them.
try {
    $db = $connect($name);
} catch (PDOException $missing) {
    try {
        $server = $connect('postgres');
        $found = $server->prepare('select 1 from pg_database where datname = ?');
        $found->execute([$name]);
        if ($found->fetchColumn()) {
            throw $missing;
        }
        $server->exec('CREATE DATABASE "' . str_replace('"', '""', $name) . '"');
        $db = $connect($name);
        echo "      Created the PostgreSQL database {$name}.\n";
    } catch (PDOException $error) {
        stop("Could not open PostgreSQL at {$host}:{$port} as {$user}.\n       " . trim($error->getMessage())
            . "\n       Check the server is running, and DB_HOST, DB_PORT, DB_USERNAME and DB_PASSWORD in admin-laravel/.env.");
    }
}

try {
    if (!$db->query("select 1 from pg_extension where extname = 'vector'")->fetchColumn()) {
        $db->exec('CREATE EXTENSION vector');
        echo "      Enabled pgvector in {$name}.\n";
    }
} catch (PDOException $error) {
    stop("pgvector is not available on the PostgreSQL at {$host}:{$port}.\n       " . trim($error->getMessage())
        . "\n       Install it for that server version (INSTALLATION.md, 4.4), then run this again.");
}

$url = 'DATABASE_URL=postgresql+asyncpg://' . rawurlencode($user) . ':' . rawurlencode($password)
    . "@{$host}:{$port}/" . rawurlencode($name);
$engineEnv = __DIR__ . '/api-engine/.env';
$lines = preg_split('/\r?\n/', rtrim(is_file($engineEnv) ? file_get_contents($engineEnv) : ''));

if (!in_array($url, $lines, true)) {
    $lines = array_values(preg_grep('/^\s*DATABASE_URL\s*=/', $lines, PREG_GREP_INVERT));
    $lines[] = $url;
    file_put_contents($engineEnv, implode(PHP_EOL, $lines) . PHP_EOL);
    echo "      Engine pointed at the portal's database.\n";
}
echo "      PostgreSQL ready: {$name} at {$host}:{$port}, with pgvector.\n";
