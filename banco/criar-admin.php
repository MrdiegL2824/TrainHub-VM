<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config.php';

$ler = static function (string $rotulo): string {
    fwrite(STDOUT, $rotulo);
    return trim((string) fgets(STDIN));
};

$nome = $ler('Nome do administrador: ');
$email = strtolower($ler('E-mail: '));
fwrite(STDOUT, 'Senha: ');
if (stripos(PHP_OS_FAMILY, 'Windows') === 0) {
    $senha = trim((string) fgets(STDIN));
} else {
    system('stty -echo');
    $senha = trim((string) fgets(STDIN));
    system('stty echo');
    fwrite(STDOUT, PHP_EOL);
}

if ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($senha) < 10) {
    fwrite(STDERR, "Informe nome, e-mail válido e senha com pelo menos 10 caracteres.\n");
    exit(1);
}

$stmt = $pdo->prepare('INSERT INTO usuarios (nome, email, senha_hash, perfil, ativo) VALUES (?, ?, ?, ?, TRUE)');
$stmt->execute([$nome, $email, password_hash($senha, PASSWORD_DEFAULT), 'admin']);
fwrite(STDOUT, "Administrador criado.\n");
