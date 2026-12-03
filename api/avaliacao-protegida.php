<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';
exigirLogin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$responderJson = static function (int $status, array $dados): never {
    http_response_code($status);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !validarCsrf($_POST['csrf_token'] ?? null)) {
    $responderJson(419, ['ok' => false, 'erro' => 'A sessão expirou. Atualize a página e tente novamente.']);
}

$usuarioId = (int) $_SESSION['usuario_id'];
$acao = (string) ($_POST['acao'] ?? '');

if ($acao === 'iniciar') {
    if (temPerfil('admin')) {
        $responderJson(403, ['ok' => false, 'erro' => 'Somente clientes podem iniciar esta avaliação.']);
    }

    $avaliacaoId = max(0, (int) ($_POST['avaliacao_id'] ?? 0));
    $stmt = $pdo->prepare(
        "SELECT av.id, av.max_tentativas, av.treinamento_id
         FROM avaliacoes av
         JOIN treinamentos t ON t.id = av.treinamento_id
         WHERE av.id = ? AND av.ativa = TRUE AND t.status = 'publicado'
         LIMIT 1"
    );
    $stmt->execute([$avaliacaoId]);
    $avaliacao = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$avaliacao) {
        $responderJson(404, ['ok' => false, 'erro' => 'Avaliação indisponível.']);
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM tentativas_avaliacao
         WHERE avaliacao_id = ? AND usuario_id = ? AND finalizado_em IS NULL
         ORDER BY iniciado_em DESC LIMIT 1'
    );
    $stmt->execute([$avaliacaoId, $usuarioId]);
    $tentativaAberta = (int) $stmt->fetchColumn();
    if ($tentativaAberta > 0) {
        $responderJson(200, ['ok' => true, 'tentativa_id' => $tentativaAberta, 'retomada' => true]);
    }

    $progresso = progressoAulasTreinamento($pdo, (int) $avaliacao['treinamento_id'], $usuarioId);
    if ($progresso['total'] < 1 || $progresso['concluidas'] < $progresso['total']) {
        $responderJson(403, ['ok' => false, 'erro' => 'Conclua todas as aulas deste treinamento antes de iniciar a avaliação.']);
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tentativas_avaliacao WHERE avaliacao_id = ? AND usuario_id = ?');
    $stmt->execute([$avaliacaoId, $usuarioId]);
    if ((int) $stmt->fetchColumn() >= (int) $avaliacao['max_tentativas']) {
        $responderJson(409, ['ok' => false, 'erro' => 'Você atingiu o limite de tentativas desta avaliação.']);
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(DISTINCT p.id)
         FROM perguntas_avaliacao p
         JOIN alternativas_avaliacao a ON a.pergunta_id = p.id
         WHERE p.avaliacao_id = ?'
    );
    $stmt->execute([$avaliacaoId]);
    if ((int) $stmt->fetchColumn() < 1) {
        $responderJson(409, ['ok' => false, 'erro' => 'Esta avaliação ainda não tem perguntas.']);
    }

    $tentativaId = inserirComId(
        $pdo,
        'INSERT INTO tentativas_avaliacao (avaliacao_id, usuario_id) VALUES (?, ?)',
        [$avaliacaoId, $usuarioId]
    );
    $responderJson(201, ['ok' => true, 'tentativa_id' => $tentativaId, 'retomada' => false]);
}

if ($acao === 'evento') {
    $tentativaId = max(0, (int) ($_POST['tentativa_id'] ?? 0));
    $tipo = (string) ($_POST['tipo'] ?? '');
    $tiposPermitidos = ['saiu_tela_cheia', 'aba_oculta', 'fechou_pagina'];
    if (!in_array($tipo, $tiposPermitidos, true)) {
        $responderJson(422, ['ok' => false, 'erro' => 'Evento inválido.']);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO eventos_tentativa_avaliacao (tentativa_id, tipo)
         SELECT ta.id, ? FROM tentativas_avaliacao ta
         WHERE ta.id = ? AND ta.usuario_id = ? AND ta.finalizado_em IS NULL'
    );
    $stmt->execute([$tipo, $tentativaId, $usuarioId]);
    if ($stmt->rowCount() < 1) {
        $responderJson(404, ['ok' => false, 'erro' => 'Tentativa não encontrada ou já concluída.']);
    }
    $responderJson(201, ['ok' => true]);
}

$responderJson(422, ['ok' => false, 'erro' => 'Ação inválida.']);
