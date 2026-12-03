<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';
exigirLogin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!temPerfil('admin')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'erro' => 'Acesso restrito.']);
    exit;
}

$depoisId = max(0, (int) ($_GET['depois'] ?? 0));
$stmt = $pdo->prepare(
    "SELECT ev.id, ev.tipo, ev.ocorrido_em, u.nome AS usuario_nome,
            av.titulo AS avaliacao_titulo, t.titulo AS treinamento_titulo
     FROM eventos_tentativa_avaliacao ev
     JOIN tentativas_avaliacao ta ON ta.id = ev.tentativa_id
     JOIN usuarios u ON u.id = ta.usuario_id
     JOIN avaliacoes av ON av.id = ta.avaliacao_id
     JOIN treinamentos t ON t.id = av.treinamento_id
     WHERE ev.id > ? AND ev.revisado_em IS NULL
     ORDER BY ev.id ASC LIMIT 20"
);
$stmt->execute([$depoisId]);
$eventos = array_map(static function (array $evento): array {
    $evento['mensagem'] = match ($evento['tipo']) {
        'saiu_tela_cheia' => 'saiu da tela cheia',
        'aba_oculta' => 'trocou de aba ou ocultou a janela',
        'fechou_pagina' => 'fechou ou saiu da página da avaliação',
        default => 'gerou um alerta durante a avaliação',
    };
    return $evento;
}, $stmt->fetchAll(PDO::FETCH_ASSOC));

echo json_encode(['ok' => true, 'eventos' => $eventos], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
