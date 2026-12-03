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

$carregarQuestoes = static function (int $avaliacaoId): array {
    global $pdo;
    $stmt = $pdo->prepare('SELECT p.id AS pergunta_id, p.enunciado, p.ordem AS pergunta_ordem, a.id AS alternativa_id, a.texto, a.ordem AS alternativa_ordem FROM perguntas_avaliacao p JOIN alternativas_avaliacao a ON a.pergunta_id=p.id WHERE p.avaliacao_id=? ORDER BY p.ordem, p.id, a.ordem, a.id');
    $stmt->execute([$avaliacaoId]);
    $questoes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $perguntaId = (int) $linha['pergunta_id'];
        if (!isset($questoes[$perguntaId])) {
            $questoes[$perguntaId] = ['id' => $perguntaId, 'enunciado' => $linha['enunciado'], 'alternativas' => []];
        }
        $questoes[$perguntaId]['alternativas'][] = ['id' => (int) $linha['alternativa_id'], 'texto' => $linha['texto']];
    }
    return array_values($questoes);
};

if ($acao === 'iniciar') {
    if (temPerfil('admin')) {
        $responderJson(403, ['ok' => false, 'erro' => 'Somente estudantes podem iniciar esta avaliação.']);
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
        $responderJson(200, ['ok' => true, 'tentativa_id' => $tentativaAberta, 'retomada' => true, 'questoes' => $carregarQuestoes($avaliacaoId)]);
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
    $responderJson(201, ['ok' => true, 'tentativa_id' => $tentativaId, 'retomada' => false, 'questoes' => $carregarQuestoes($avaliacaoId)]);
}

if ($acao === 'finalizar') {
    if (temPerfil('admin')) {
        $responderJson(403, ['ok' => false, 'erro' => 'Somente estudantes podem finalizar esta avaliação.']);
    }
    $tentativaId = max(0, (int) ($_POST['tentativa_id'] ?? 0));
    $stmt = $pdo->prepare('SELECT ta.avaliacao_id, av.nota_minima, av.titulo FROM tentativas_avaliacao ta JOIN avaliacoes av ON av.id=ta.avaliacao_id WHERE ta.id=? AND ta.usuario_id=? AND ta.finalizado_em IS NULL AND av.ativa=TRUE LIMIT 1');
    $stmt->execute([$tentativaId, $usuarioId]);
    $tentativa = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tentativa) {
        $responderJson(404, ['ok' => false, 'erro' => 'Tentativa não encontrada ou já finalizada.']);
    }
    $questoes = $carregarQuestoes((int) $tentativa['avaliacao_id']);
    $respostas = (array) ($_POST['respostas'] ?? []);
    if (!$questoes) {
        $responderJson(409, ['ok' => false, 'erro' => 'A avaliação não possui questões disponíveis.']);
    }
    $acertos = 0;
    $respostasValidas = [];
    foreach ($questoes as $questao) {
        $perguntaId = (int) $questao['id'];
        $alternativaId = (int) ($respostas[(string) $perguntaId] ?? $respostas[$perguntaId] ?? 0);
        $idsAlternativas = array_column($questao['alternativas'], 'id');
        if (!in_array($alternativaId, $idsAlternativas, true)) {
            $responderJson(422, ['ok' => false, 'erro' => 'Marque uma alternativa em todas as questões.']);
        }
        $respostasValidas[$perguntaId] = $alternativaId;
    }
    try {
        $pdo->beginTransaction();
        $stmtAlternativa = $pdo->prepare('SELECT correta FROM alternativas_avaliacao WHERE id=? AND pergunta_id=?');
        $stmtResposta = $pdo->prepare('INSERT INTO respostas_avaliacao (tentativa_id, pergunta_id, alternativa_id, correta) VALUES (?, ?, ?, ?)');
        foreach ($questoes as $questao) {
            $perguntaId = (int) $questao['id'];
            $alternativaId = $respostasValidas[$perguntaId];
            $stmtAlternativa->execute([$alternativaId, $perguntaId]);
            $correta = valorBooleano($stmtAlternativa->fetchColumn());
            $acertos += $correta ? 1 : 0;
            $stmtResposta->execute([$tentativaId, $perguntaId, $alternativaId, $correta]);
        }
        $nota = round($acertos / count($questoes) * 10, 2);
        $aprovado = $nota >= (float) $tentativa['nota_minima'];
        $stmt = $pdo->prepare('UPDATE tentativas_avaliacao SET nota=?, aprovado=?, finalizado_em=CURRENT_TIMESTAMP WHERE id=? AND usuario_id=? AND finalizado_em IS NULL');
        $stmt->execute([$nota, $aprovado, $tentativaId, $usuarioId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('A tentativa já foi concluída.');
        }
        registrarAtividade($pdo, $usuarioId, 'concluiu a avaliação', (string) $tentativa['titulo']);
        $pdo->commit();
        $responderJson(200, ['ok' => true, 'nota' => $nota, 'acertos' => $acertos, 'total' => count($questoes), 'aprovado' => $aprovado]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        registrarErro($pdo, 'finalizacao de avaliacao', $e);
        $responderJson(500, ['ok' => false, 'erro' => 'Não foi possível finalizar a avaliação.']);
    }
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
