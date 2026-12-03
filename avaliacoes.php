<?php
declare(strict_types=1);

require_once 'config.php';
exigirLogin();

$ehAdmin = temPerfil('admin');
$usuarioId = (int) $_SESSION['usuario_id'];
$erro = '';
$sucesso = '';
$resultado = null;
$avaliacaoId = max(0, (int) ($_GET['id'] ?? $_POST['avaliacao_id'] ?? 0));
$treinamentoId = max(0, (int) ($_GET['treinamento_id'] ?? $_POST['treinamento_id'] ?? 0));
$editarAvaliacaoId = max(0, (int) ($_GET['editar'] ?? $_POST['editar_avaliacao_id'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string) ($_POST['acao'] ?? '');
    if (!validarCsrf($_POST['csrf_token'] ?? null)) {
        $erro = 'A solicitação expirou. Atualize a página e tente novamente.';
    } elseif (in_array($acao, ['salvar_avaliacao', 'adicionar_pergunta', 'excluir_avaliacao', 'excluir_pergunta'], true) && !$ehAdmin) {
        http_response_code(403);
        exit('Acesso restrito aos administradores.');
    } else {
        try {
            if ($acao === 'salvar_avaliacao') {
                $titulo = trim((string) ($_POST['titulo'] ?? ''));
                $descricao = trim((string) ($_POST['descricao'] ?? ''));
                $notaMinima = (float) ($_POST['nota_minima'] ?? 6);
                $maxTentativas = max(1, min(10, (int) ($_POST['max_tentativas'] ?? 3)));
                $ativa = isset($_POST['ativa']);
                if ($treinamentoId < 1 || mb_strlen($titulo) < 3 || $notaMinima < 0 || $notaMinima > 10) {
                    $erro = 'Informe treinamento, título e nota mínima entre 0 e 10.';
                } else {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM avaliacoes WHERE treinamento_id = ? AND id <> ?');
                    $stmt->execute([$treinamentoId, $editarAvaliacaoId]);
                    if ((int) $stmt->fetchColumn() > 0) {
                        $erro = 'Cada treinamento pode ter somente uma avaliação. Edite a avaliação existente.';
                    } elseif ($editarAvaliacaoId > 0) {
                        $stmt = $pdo->prepare('UPDATE avaliacoes SET treinamento_id = ?, titulo = ?, descricao = ?, nota_minima = ?, ativa = ?, max_tentativas = ?, atualizado_em = CURRENT_TIMESTAMP WHERE id = ?');
                        $stmt->execute([$treinamentoId, $titulo, $descricao, $notaMinima, $ativa, $maxTentativas, $editarAvaliacaoId]);
                        registrarAtividade($pdo, $usuarioId, 'editou a avaliação', $titulo);
                        $avaliacaoId = $editarAvaliacaoId;
                        $sucesso = 'Avaliação atualizada.';
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO avaliacoes (treinamento_id, titulo, descricao, nota_minima, ativa, max_tentativas) VALUES (?, ?, ?, ?, ?, ?)');
                        $stmt->execute([$treinamentoId, $titulo, $descricao, $notaMinima, $ativa, $maxTentativas]);
                        registrarAtividade($pdo, $usuarioId, 'criou a avaliação', $titulo);
                        $sucesso = 'Avaliação cadastrada.';
                    }
                }
            } elseif ($acao === 'adicionar_pergunta') {
                $enunciado = trim((string) ($_POST['enunciado'] ?? ''));
                $alternativas = array_map(static fn ($item) => trim((string) $item), (array) ($_POST['alternativas'] ?? []));
                $correta = (int) ($_POST['correta'] ?? -1);
                if ($avaliacaoId < 1 || mb_strlen($enunciado) < 5 || count($alternativas) !== 4 || in_array('', $alternativas, true) || $correta < 0 || $correta > 3) {
                    $erro = 'Informe o enunciado, quatro alternativas e marque a resposta correta.';
                } else {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) + 1 FROM perguntas_avaliacao WHERE avaliacao_id = ?');
                    $stmt->execute([$avaliacaoId]);
                    $ordem = (int) $stmt->fetchColumn();
                    $perguntaId = inserirComId($pdo, 'INSERT INTO perguntas_avaliacao (avaliacao_id, enunciado, ordem) VALUES (?, ?, ?)', [$avaliacaoId, $enunciado, $ordem]);
                    $stmt = $pdo->prepare('INSERT INTO alternativas_avaliacao (pergunta_id, texto, correta, ordem) VALUES (?, ?, ?, ?)');
                    foreach ($alternativas as $indice => $texto) {
                        $stmt->execute([$perguntaId, $texto, $indice === $correta, $indice + 1]);
                    }
                    registrarAtividade($pdo, $usuarioId, 'adicionou uma pergunta', $enunciado);
                    $pdo->commit();
                    $sucesso = 'Pergunta adicionada.';
                }
            } elseif ($acao === 'excluir_pergunta') {
                $perguntaId = (int) ($_POST['pergunta_id'] ?? 0);
                $stmt = $pdo->prepare('DELETE FROM perguntas_avaliacao WHERE id = ?');
                $stmt->execute([$perguntaId]);
                $sucesso = 'Pergunta removida.';
            } elseif ($acao === 'excluir_avaliacao') {
                $stmt = $pdo->prepare('SELECT titulo FROM avaliacoes WHERE id = ?');
                $stmt->execute([$avaliacaoId]);
                $titulo = $stmt->fetchColumn();
                if ($titulo !== false) {
                    $stmt = $pdo->prepare('DELETE FROM avaliacoes WHERE id = ?');
                    $stmt->execute([$avaliacaoId]);
                    registrarAtividade($pdo, $usuarioId, 'removeu a avaliação', (string) $titulo);
                }
                $avaliacaoId = 0;
                $sucesso = 'Avaliação removida.';
            } elseif ($acao === 'responder') {
                if ($ehAdmin) {
                    http_response_code(403);
                    exit('A avaliação do aluno não pode ser respondida por uma conta administrativa.');
                }
                $stmt = $pdo->prepare("SELECT av.*, t.titulo AS treinamento_titulo FROM avaliacoes av JOIN treinamentos t ON t.id = av.treinamento_id WHERE av.id = ? AND av.ativa = TRUE AND t.status = 'publicado' LIMIT 1");
                $stmt->execute([$avaliacaoId]);
                $avaliacaoResponder = $stmt->fetch();
                $tentativaId = max(0, (int) ($_POST['tentativa_id'] ?? 0));
                $stmtTentativa = $pdo->prepare('SELECT id FROM tentativas_avaliacao WHERE id = ? AND avaliacao_id = ? AND usuario_id = ? AND finalizado_em IS NULL');
                $stmtTentativa->execute([$tentativaId, $avaliacaoId, $usuarioId]);
                if (!$avaliacaoResponder || !$stmtTentativa->fetchColumn()) {
                    $erro = 'Avaliação indisponível. Inicie uma nova tentativa antes de responder.';
                } else {
                    $stmt = $pdo->prepare('SELECT p.id AS pergunta_id, a.id AS alternativa_id, a.correta FROM perguntas_avaliacao p JOIN alternativas_avaliacao a ON a.pergunta_id = p.id WHERE p.avaliacao_id = ? ORDER BY p.ordem, a.ordem');
                    $stmt->execute([$avaliacaoId]);
                    $opcoes = $stmt->fetchAll();
                    $porPergunta = [];
                    foreach ($opcoes as $opcao) {
                        $porPergunta[(int) $opcao['pergunta_id']][(int) $opcao['alternativa_id']] = valorBooleano($opcao['correta']);
                    }
                    $respostas = (array) ($_POST['respostas'] ?? []);
                    $respostasValidas = [];
                    foreach ($porPergunta as $perguntaId => $alternativasPermitidas) {
                        $alternativaId = (int) ($respostas[$perguntaId] ?? 0);
                        if (!array_key_exists($alternativaId, $alternativasPermitidas)) {
                            $erro = 'Responda todas as perguntas antes de finalizar.';
                            break;
                        }
                        $respostasValidas[$perguntaId] = $alternativaId;
                    }
                    if (!$porPergunta) {
                        $erro = 'A avaliação ainda não possui perguntas.';
                    } elseif ($erro === '') {
                        $acertos = 0;
                        $pdo->beginTransaction();
                        $stmtResposta = $pdo->prepare('INSERT INTO respostas_avaliacao (tentativa_id, pergunta_id, alternativa_id, correta) VALUES (?, ?, ?, ?)');
                        foreach ($porPergunta as $perguntaId => $alternativasPermitidas) {
                            $alternativaId = $respostasValidas[$perguntaId];
                            $correta = $alternativasPermitidas[$alternativaId];
                            $acertos += $correta ? 1 : 0;
                            $stmtResposta->execute([$tentativaId, $perguntaId, $alternativaId, $correta]);
                        }
                        $nota = round(($acertos / count($porPergunta)) * 10, 2);
                        $aprovado = $nota >= (float) $avaliacaoResponder['nota_minima'];
                        $stmt = $pdo->prepare('UPDATE tentativas_avaliacao SET nota = ?, aprovado = ?, finalizado_em = CURRENT_TIMESTAMP WHERE id = ? AND usuario_id = ? AND finalizado_em IS NULL');
                        $stmt->execute([$nota, $aprovado, $tentativaId, $usuarioId]);
                        if ($stmt->rowCount() !== 1) {
                            throw new RuntimeException('A tentativa já foi finalizada ou não pertence ao usuário.');
                        }
                        registrarAtividade($pdo, $usuarioId, 'concluiu a avaliação', (string) $avaliacaoResponder['titulo']);
                        $pdo->commit();
                        $resultado = ['nota' => $nota, 'aprovado' => $aprovado, 'acertos' => $acertos, 'total' => count($porPergunta)];
                        $sucesso = 'Avaliação concluída.';
                    }
                }
            } else {
                $erro = 'Ação inválida.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            registrarErro($pdo, 'gerenciamento de avaliacoes', $e);
            $erro = 'Não foi possível concluir a operação agora.';
        }
    }
}

$treinamentos = $pdo->query('SELECT id, titulo FROM treinamentos ORDER BY titulo')->fetchAll();
$edicaoAvaliacao = ['id' => 0, 'treinamento_id' => $treinamentoId, 'titulo' => '', 'descricao' => '', 'nota_minima' => '6', 'max_tentativas' => 3, 'ativa' => true];
if ($ehAdmin && $editarAvaliacaoId > 0) {
    $stmt = $pdo->prepare('SELECT id, treinamento_id, titulo, descricao, nota_minima, max_tentativas, ativa FROM avaliacoes WHERE id = ? LIMIT 1');
    $stmt->execute([$editarAvaliacaoId]);
    $edicaoAvaliacao = $stmt->fetch() ?: $edicaoAvaliacao;
    $treinamentoId = (int) $edicaoAvaliacao['treinamento_id'];
}
$sqlAvaliacoes = "SELECT av.*, t.titulo AS treinamento_titulo, COUNT(p.id) AS total_perguntas FROM avaliacoes av JOIN treinamentos t ON t.id = av.treinamento_id LEFT JOIN perguntas_avaliacao p ON p.avaliacao_id = av.id";
$filtros = [];
$params = [];
if (!$ehAdmin) { $filtros[] = "av.ativa = TRUE AND t.status = 'publicado'"; }
if ($treinamentoId > 0) { $filtros[] = 'av.treinamento_id = ?'; $params[] = $treinamentoId; }
if ($filtros) { $sqlAvaliacoes .= ' WHERE ' . implode(' AND ', $filtros); }
$sqlAvaliacoes .= ' GROUP BY av.id, t.titulo ORDER BY av.criado_em DESC';
$stmt = $pdo->prepare($sqlAvaliacoes); $stmt->execute($params); $avaliacoes = $stmt->fetchAll();
$progressoPorTreinamento = [];
if (!$ehAdmin) {
    foreach ($avaliacoes as &$avaliacao) {
        $treinamentoAvaliadoId = (int) $avaliacao['treinamento_id'];
        if (!isset($progressoPorTreinamento[$treinamentoAvaliadoId])) {
            $progressoPorTreinamento[$treinamentoAvaliadoId] = progressoAulasTreinamento($pdo, $treinamentoAvaliadoId, $usuarioId);
        }
        $avaliacao['progresso_aulas'] = $progressoPorTreinamento[$treinamentoAvaliadoId];
    }
    unset($avaliacao);
}

$avaliacaoSelecionada = null; $perguntas = []; $avaliacaoLiberadaSelecionada = $ehAdmin;
$mensagemAvaliacaoBloqueada = '';
if ($avaliacaoId > 0) {
    $sqlSelecionada = 'SELECT av.*, t.titulo AS treinamento_titulo FROM avaliacoes av JOIN treinamentos t ON t.id = av.treinamento_id WHERE av.id = ?';
    if (!$ehAdmin) { $sqlSelecionada .= " AND av.ativa = TRUE AND t.status = 'publicado'"; }
    $sqlSelecionada .= ' LIMIT 1';
    $stmt = $pdo->prepare($sqlSelecionada);
    $stmt->execute([$avaliacaoId]); $avaliacaoSelecionada = $stmt->fetch();
    if ($avaliacaoSelecionada) {
        if (!$ehAdmin) {
            $progressoSelecionada = progressoAulasTreinamento($pdo, (int) $avaliacaoSelecionada['treinamento_id'], $usuarioId);
            $avaliacaoLiberadaSelecionada = $progressoSelecionada['total'] > 0
                && $progressoSelecionada['concluidas'] >= $progressoSelecionada['total'];
            if (!$avaliacaoLiberadaSelecionada) {
                $mensagemAvaliacaoBloqueada = $progressoSelecionada['total'] > 0
                    ? 'Conclua todas as aulas deste treinamento para liberar a avaliação (' . $progressoSelecionada['concluidas'] . '/' . $progressoSelecionada['total'] . ').'
                    : 'Este treinamento ainda não possui aulas publicadas.';
            }
        }
        if ($avaliacaoLiberadaSelecionada) {
            $stmt = $pdo->prepare('SELECT p.id AS pergunta_id, p.enunciado, p.ordem, a.id AS alternativa_id, a.texto, a.correta FROM perguntas_avaliacao p LEFT JOIN alternativas_avaliacao a ON a.pergunta_id = p.id WHERE p.avaliacao_id = ? ORDER BY p.ordem, a.ordem');
            $stmt->execute([$avaliacaoId]);
            foreach ($stmt->fetchAll() as $linha) {
                $pid = (int) $linha['pergunta_id'];
                $perguntas[$pid]['enunciado'] = $linha['enunciado'];
                $perguntas[$pid]['ordem'] = $linha['ordem'];
                if ($linha['alternativa_id'] !== null) { $perguntas[$pid]['alternativas'][] = $linha; }
            }
        }
    }
}
$stmt = $pdo->prepare('SELECT ta.nota, ta.aprovado, ta.finalizado_em, av.titulo, t.titulo AS treinamento_titulo FROM tentativas_avaliacao ta JOIN avaliacoes av ON av.id = ta.avaliacao_id JOIN treinamentos t ON t.id = av.treinamento_id WHERE ta.usuario_id = ? AND ta.finalizado_em IS NOT NULL ORDER BY ta.finalizado_em DESC LIMIT 10');
$stmt->execute([$usuarioId]); $historico = $stmt->fetchAll();
$visaoAvaliacaoUnica = !$ehAdmin && $avaliacaoId > 0;
?><!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TrainHub - Avaliações</title><link rel="stylesheet" href="css/app.css?v=1.0"><style>.avaliacao-card{display:grid;gap:10px}.pergunta{padding:16px;border:2px solid transparent;border-radius:11px;background:var(--th-card)}.pergunta.sem-resposta{border-color:#ef4444;box-shadow:0 0 0 1px rgba(239,68,68,.3)}.pergunta.sem-resposta legend,.pergunta.sem-resposta .alternativa{color:#ff7777}.pergunta.sem-resposta input{accent-color:#ef4444;outline:1px solid #ef4444}.alternativa{display:flex;gap:9px;align-items:flex-start;margin-top:9px;color:var(--th-muted)}.alternativa input{margin-top:2px}.prova-rodape{display:flex;justify-content:flex-end;padding:16px 0}.prova-rodape button:disabled{opacity:.5;cursor:not-allowed}.prova-confirmacao{position:fixed;top:18px;right:18px;z-index:100001;width:min(360px,calc(100vw - 32px));padding:20px;border:1px solid rgba(255,255,255,.14);border-radius:14px;background:var(--th-panel,var(--th-card));color:var(--th-text);box-shadow:0 14px 44px rgba(0,0,0,.34)}.prova-confirmacao h2{margin:0 0 8px;font-size:19px}.prova-confirmacao p{margin:0 0 18px;color:var(--th-muted);line-height:1.45}.prova-confirmacao-acoes{display:flex;justify-content:flex-end;gap:9px}.resultado{padding:22px;text-align:center}.resultado strong{display:block;font-size:34px}.questoes-admin{display:grid;gap:10px;margin-top:15px}.correta{color:var(--th-green)}@media(max-width:560px){.prova-confirmacao{top:10px;right:10px}}</style></head>
<body><header class="th-topbar"><a class="th-logo" href="inicio.php"><img src="assets/logo.png" alt="TrainHub"></a><a class="th-avatar" href="perfil.php">●</a></header><main class="th-shell"><a class="th-back" href="<?php echo $ehAdmin ? 'dashboard.php' : 'inicio.php'; ?>">←</a><div class="th-heading"><div><h1>Avaliações</h1><p><?php echo $ehAdmin ? 'Crie avaliações e acompanhe os resultados.' : 'Responda às avaliações dos seus treinamentos.'; ?></p></div></div>
<?php if ($erro !== ''): ?><p class="th-alert th-alert-error"><?php echo esc($erro); ?></p><?php endif; ?><?php if ($sucesso !== ''): ?><p class="th-alert th-alert-success"><?php echo esc($sucesso); ?></p><?php endif; ?>
<?php if ($resultado): ?><section class="th-panel resultado"><strong><?php echo number_format((float) $resultado['nota'], 1, ',', ''); ?></strong><p><?php echo $resultado['acertos']; ?> de <?php echo $resultado['total']; ?> respostas corretas</p><span class="th-badge <?php echo $resultado['aprovado'] ? 'th-badge-success' : 'th-badge-danger'; ?>"><?php echo $resultado['aprovado'] ? 'Aprovado' : 'Reprovado'; ?></span></section><?php endif; ?>
<?php if (!$visaoAvaliacaoUnica): ?><div class="th-grid" style="margin-top:20px">
<section class="th-panel">
    <h2>Avaliações disponíveis</h2>
    <div class="th-list">
        <?php if (!$avaliacoes): ?><p class="th-empty">Nenhuma avaliação disponível.</p><?php endif; ?>
        <?php foreach ($avaliacoes as $avaliacao):
            $progressoAvaliacao = $avaliacao['progresso_aulas'] ?? ['total' => 0, 'concluidas' => 0];
            $liberada = $ehAdmin || ($progressoAvaliacao['total'] > 0 && $progressoAvaliacao['concluidas'] >= $progressoAvaliacao['total']);
        ?>
        <article class="th-card avaliacao-card">
            <div class="th-card-row"><div><span class="th-meta"><?php echo esc($avaliacao['treinamento_titulo']); ?></span><h3><?php echo esc($avaliacao['titulo']); ?></h3></div><span class="th-badge"><?php echo (int) $avaliacao['total_perguntas']; ?> perguntas</span></div>
            <p><?php echo esc($avaliacao['descricao'] ?: 'Sem descrição.'); ?></p>
            <div class="th-card-row">
                <span class="th-meta">Nota mínima <?php echo esc($avaliacao['nota_minima']); ?> · até <?php echo (int) $avaliacao['max_tentativas']; ?> tentativas</span>
                <div class="th-actions">
                    <?php if ($liberada): ?><a class="th-button" href="avaliacoes.php?id=<?php echo (int) $avaliacao['id']; ?>"><?php echo $ehAdmin ? 'Abrir' : 'Iniciar avaliação'; ?></a><?php else: ?><span class="th-badge th-badge-warning"><?php echo $progressoAvaliacao['total'] > 0 ? 'Aulas concluídas ' . $progressoAvaliacao['concluidas'] . '/' . $progressoAvaliacao['total'] : 'Sem aulas publicadas'; ?></span><?php endif; ?>
                    <?php if ($ehAdmin): ?><form method="post" onsubmit="return confirm('Remover esta avaliação e suas tentativas?')"><?php echo csrfInput(); ?><input type="hidden" name="acao" value="excluir_avaliacao"><input type="hidden" name="avaliacao_id" value="<?php echo (int) $avaliacao['id']; ?>"><button class="th-button th-button-danger">Remover</button></form><?php endif; ?>
                </div>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
</section>
<aside class="th-panel"><?php if ($ehAdmin): ?><h2>Nova avaliação</h2><form class="th-form" method="post"><?php echo csrfInput(); ?><input type="hidden" name="acao" value="salvar_avaliacao"><label class="th-field">Treinamento<select name="treinamento_id" required><option value="">Selecione</option><?php foreach ($treinamentos as $treinamento): ?><option value="<?php echo (int) $treinamento['id']; ?>"><?php echo esc($treinamento['titulo']); ?></option><?php endforeach; ?></select></label><label class="th-field">Título<input name="titulo" maxlength="200" required></label><label class="th-field">Descrição<textarea name="descricao"></textarea></label><div class="th-form-row"><label class="th-field">Nota mínima<input name="nota_minima" type="number" min="0" max="10" step="0.1" value="6" required></label><label class="th-field">Tentativas<input name="max_tentativas" type="number" min="1" max="10" value="3" required></label></div><label><input name="ativa" type="checkbox" checked> Disponível para os alunos</label><button class="th-button">Cadastrar avaliação</button></form><?php else: ?><h2>Seu histórico</h2><div class="th-list"><?php if (!$historico): ?><p class="th-empty">Você ainda não concluiu avaliações.</p><?php endif; ?><?php foreach ($historico as $tentativa): ?><div class="th-card"><strong><?php echo esc($tentativa['titulo']); ?></strong><p class="th-meta"><?php echo esc($tentativa['treinamento_titulo']); ?></p><span class="th-badge <?php echo valorBooleano($tentativa['aprovado']) ? 'th-badge-success' : 'th-badge-danger'; ?>"><?php echo number_format((float) $tentativa['nota'], 1, ',', ''); ?> · <?php echo valorBooleano($tentativa['aprovado']) ? 'Aprovado' : 'Reprovado'; ?></span></div><?php endforeach; ?></div><?php endif; ?></aside></div><?php endif; ?>
<?php if ($visaoAvaliacaoUnica && !$avaliacaoSelecionada): ?><section class="th-panel" style="margin-top:20px"><p class="th-empty">Esta avaliação não está disponível.</p></section><?php endif; ?>
<?php if ($avaliacaoSelecionada): ?>
<section class="th-panel" style="margin-top:22px">
    <h2><?php echo esc($avaliacaoSelecionada['titulo']); ?></h2>
    <p class="th-meta"><?php echo esc($avaliacaoSelecionada['treinamento_titulo']); ?></p>
    <?php if (!$avaliacaoLiberadaSelecionada): ?>
        <p class="th-alert" style="background:var(--th-card-2);color:var(--th-text)"><?php echo esc($mensagemAvaliacaoBloqueada); ?></p>
    <?php elseif ($ehAdmin): ?>
        <form class="th-form" method="post" style="margin-top:16px"><?php echo csrfInput(); ?><input type="hidden" name="acao" value="adicionar_pergunta"><input type="hidden" name="avaliacao_id" value="<?php echo $avaliacaoId; ?>"><label class="th-field">Enunciado<textarea name="enunciado" required></textarea></label><?php for ($i=0;$i<4;$i++): ?><div class="th-card-row"><label class="th-field" style="flex:1">Alternativa <?php echo $i+1; ?><input name="alternativas[]" required></label><label><input type="radio" name="correta" value="<?php echo $i; ?>" required> correta</label></div><?php endfor; ?><button class="th-button">Adicionar pergunta</button></form>
        <div class="questoes-admin"><?php foreach ($perguntas as $pid=>$pergunta): ?><div class="pergunta"><div class="th-card-row"><strong><?php echo (int) $pergunta['ordem']; ?>. <?php echo esc($pergunta['enunciado']); ?></strong><form method="post" onsubmit="return confirm('Remover esta pergunta?')"><?php echo csrfInput(); ?><input type="hidden" name="acao" value="excluir_pergunta"><input type="hidden" name="avaliacao_id" value="<?php echo $avaliacaoId; ?>"><input type="hidden" name="pergunta_id" value="<?php echo $pid; ?>"><button class="th-button th-button-danger">Remover</button></form></div><?php foreach ($pergunta['alternativas'] ?? [] as $alternativa): ?><div class="<?php echo valorBooleano($alternativa['correta']) ? 'correta' : 'th-meta'; ?>">• <?php echo esc($alternativa['texto']); ?></div><?php endforeach; ?></div><?php endforeach; ?></div>
    <?php elseif (!$perguntas): ?>
        <p class="th-empty">Esta avaliação ainda não possui perguntas.</p>
    <?php else: ?>
        <form class="th-form" method="post"><?php echo csrfInput(); ?><input type="hidden" name="acao" value="responder"><input type="hidden" name="avaliacao_id" value="<?php echo $avaliacaoId; ?>"><?php foreach ($perguntas as $pid=>$pergunta): ?><fieldset class="pergunta"><legend><strong><?php echo (int) $pergunta['ordem']; ?>. <?php echo esc($pergunta['enunciado']); ?></strong></legend><?php foreach ($pergunta['alternativas'] ?? [] as $alternativa): ?><label class="alternativa"><input type="radio" name="respostas[<?php echo $pid; ?>]" value="<?php echo (int) $alternativa['alternativa_id']; ?>" required><span><?php echo esc($alternativa['texto']); ?></span></label><?php endforeach; ?></fieldset><?php endforeach; ?><div class="prova-rodape"><button class="th-button" type="submit" disabled>Finalizar avaliação</button></div></form>
    <?php endif; ?>
</section>
<?php endif; ?>
</main>
<script>
(function () {
    var form = document.querySelector('form input[name="acao"][value="responder"]');
    if (!form) return;
    form = form.form;
    form.id = 'prova-form';
    form.noValidate = true;
    var finalizeButton = form.querySelector('button[type="submit"]');
    var csrf = form.querySelector('input[name="csrf_token"]');
    var assessment = form.querySelector('input[name="avaliacao_id"]');
    if (!csrf || !assessment) return;
    document.body.classList.add('prova-preparando');

    var attemptInput = document.createElement('input');
    attemptInput.type = 'hidden';
    attemptInput.name = 'tentativa_id';
    attemptInput.value = '';
    form.appendChild(attemptInput);
    form.hidden = true;

    var prep = document.createElement('section');
    prep.className = 'th-panel prova-preparo';
    prep.innerHTML = '<div><span class="th-badge">Avaliação monitorada</span><h3>Prepare-se para iniciar</h3><p>Ao começar, a avaliação abrirá em tela cheia. Sair da tela cheia, trocar de aba ou fechar esta página será registrado para o professor.</p><p>Durante a tentativa, o menu do botão direito e atalhos comuns de pesquisa do navegador ficam desativados.</p><p class="th-meta">As respostas são conferidas no servidor. O modo de tela cheia não impede o uso de outro dispositivo.</p></div><button class="th-button" type="button">Iniciar em tela cheia</button><p class="th-alert th-alert-error" role="alert" hidden></p>';
    form.parentNode.insertBefore(prep, form);

    var aviso = document.createElement('section');
    aviso.className = 'th-panel prova-retomada';
    aviso.hidden = true;
    aviso.setAttribute('aria-live', 'assertive');
    aviso.innerHTML = '<div><span class="th-badge th-badge-warning">Saída registrada</span><h3>Você saiu da tela cheia</h3><p>O professor será informado sobre esta saída. Retorne à tela cheia para continuar.</p></div><button class="th-button" type="button">Voltar para a avaliação</button>';
    form.parentNode.insertBefore(aviso, form);

    var confirmacao = document.createElement('aside');
    confirmacao.className = 'prova-confirmacao';
    confirmacao.hidden = true;
    confirmacao.setAttribute('role', 'dialog');
    confirmacao.setAttribute('aria-modal', 'false');
    confirmacao.setAttribute('aria-labelledby', 'confirmar-finalizacao-titulo');
    confirmacao.innerHTML = '<h2 id="confirmar-finalizacao-titulo">Finalizar avaliação?</h2><p>Depois de finalizar, não será possível alterar suas respostas.</p><div class="prova-confirmacao-acoes"><button class="th-button th-button-secondary" type="button" data-cancelar>Continuar respondendo</button><button class="th-button" type="button" data-confirmar>Finalizar</button></div>';
    form.parentNode.insertBefore(confirmacao, form.nextSibling);
    var cancelarFinalizacao = confirmacao.querySelector('[data-cancelar]');
    var confirmarFinalizacao = confirmacao.querySelector('[data-confirmar]');

    var iniciar = prep.querySelector('button');
    var erro = prep.querySelector('[role="alert"]');
    var ativo = false;
    var entrouEmTelaCheia = false;
    var finalizando = false;
    var bloqueadoPorSaida = false;
    var ultimaOcultacao = 0;

    function todasRespondidas() {
        return Array.from(form.querySelectorAll('fieldset.pergunta')).every(function (pergunta) {
            return !!pergunta.querySelector('input[type="radio"]:checked');
        });
    }

    function atualizarBotaoFinalizar() {
        finalizeButton.disabled = !todasRespondidas();
    }

    function destacarPendentes(pendentes) {
        pendentes.forEach(function (pergunta) {
            pergunta.classList.add('sem-resposta');
            window.setTimeout(function () { pergunta.classList.remove('sem-resposta'); }, 2000);
        });
    }

    function registrarEvento(tipo) {
        if (!ativo) return;
        var dados = new URLSearchParams({
            acao: 'evento', csrf_token: csrf.value,
            tentativa_id: attemptInput.value, tipo: tipo
        });
        if (navigator.sendBeacon) {
            navigator.sendBeacon('api/avaliacao-protegida.php', dados);
        } else {
            fetch('api/avaliacao-protegida.php', { method: 'POST', body: dados, credentials: 'same-origin', keepalive: true }).catch(function () {});
        }
    }

    function pedirTelaCheia() {
        if (!document.documentElement.requestFullscreen) {
            throw new Error('Este navegador não permite iniciar a avaliação em tela cheia. Use uma versão atual do Chrome, Edge ou Firefox.');
        }
        return document.documentElement.requestFullscreen();
    }

    async function iniciarProva() {
        erro.hidden = true;
        iniciar.disabled = true;
        try {
            await pedirTelaCheia();
            entrouEmTelaCheia = true;
            var resposta = await fetch('api/avaliacao-protegida.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body: new URLSearchParams({ acao: 'iniciar', csrf_token: csrf.value, avaliacao_id: assessment.value })
            });
            var dados = await resposta.json();
            if (!resposta.ok || !dados.ok) throw new Error(dados.erro || 'Não foi possível iniciar a avaliação.');
            attemptInput.value = String(dados.tentativa_id);
            ativo = true;
            document.body.classList.remove('prova-preparando');
            document.body.classList.add('prova-ativa');
            prep.hidden = true;
            if (!document.fullscreenElement) {
                bloqueadoPorSaida = true;
                aviso.hidden = false;
                registrarEvento('saiu_tela_cheia');
            } else {
                form.hidden = false;
                form.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        } catch (falha) {
            if (document.fullscreenElement) await document.exitFullscreen().catch(function () {});
            erro.textContent = falha.message || 'Não foi possível iniciar. Tente novamente.';
            erro.hidden = false;
            iniciar.disabled = false;
        }
    }

    function retomarProva() {
        pedirTelaCheia().then(function () {
            bloqueadoPorSaida = false;
            aviso.hidden = true;
            document.body.classList.add('prova-ativa');
            form.hidden = false;
        }).catch(function () {
            aviso.querySelector('p').textContent = 'O professor já foi informado. Autorize a tela cheia no navegador para continuar a avaliação.';
        });
    }

    iniciar.addEventListener('click', iniciarProva);
    aviso.querySelector('button').addEventListener('click', retomarProva);
    document.addEventListener('fullscreenchange', function () {
        if (!ativo || !entrouEmTelaCheia || document.fullscreenElement) return;
        registrarEvento('saiu_tela_cheia');
        bloqueadoPorSaida = true;
        aviso.hidden = false;
        form.hidden = true;
        aviso.scrollIntoView({ block: 'center' });
    });

    document.addEventListener('visibilitychange', function () {
        if (ativo && document.hidden && Date.now() - ultimaOcultacao > 1500) {
            ultimaOcultacao = Date.now();
            registrarEvento('aba_oculta');
        }
    });
    window.addEventListener('pagehide', function () {
        if (ativo && !finalizando) registrarEvento('fechou_pagina');
    });
    window.addEventListener('beforeunload', function (event) {
        if (!ativo || finalizando) return;
        event.preventDefault();
        event.returnValue = '';
    });
    form.addEventListener('change', function (event) {
        var pergunta = event.target.closest('fieldset.pergunta');
        if (pergunta && event.target.checked) pergunta.classList.remove('sem-resposta');
        atualizarBotaoFinalizar();
    });
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!ativo || bloqueadoPorSaida || !document.fullscreenElement) {
            erro.textContent = 'Retorne à tela cheia para continuar a avaliação.';
            erro.hidden = false;
            return;
        }
        var perguntas = Array.from(form.querySelectorAll('fieldset.pergunta'));
        var pendentes = perguntas.filter(function (pergunta) { return !pergunta.querySelector('input[type="radio"]:checked'); });
        if (pendentes.length) {
            destacarPendentes(pendentes);
            atualizarBotaoFinalizar();
            pendentes[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            pendentes[0].querySelector('input[type="radio"]')?.focus();
            return;
        }
        confirmacao.hidden = false;
        confirmarFinalizacao.focus();
    });
    cancelarFinalizacao.addEventListener('click', function () {
        confirmacao.hidden = true;
        finalizeButton.focus();
    });
    confirmarFinalizacao.addEventListener('click', function () {
        if (!todasRespondidas()) {
            confirmacao.hidden = true;
            atualizarBotaoFinalizar();
            return;
        }
        finalizando = true;
        HTMLFormElement.prototype.submit.call(form);
    });
    atualizarBotaoFinalizar();

    document.addEventListener('contextmenu', function (event) {
        if (ativo) event.preventDefault();
    }, true);
    ['copy', 'cut', 'paste', 'dragstart'].forEach(function (tipo) {
        document.addEventListener(tipo, function (event) { if (ativo) event.preventDefault(); }, true);
    });
    document.addEventListener('keydown', function (event) {
        if (!ativo) return;
        var tecla = event.key.toLowerCase();
        var modificador = event.ctrlKey || event.metaKey;
        var atalhos = modificador && ['f', 'g', 'h', 'j', 'p', 'q', 's', 'u', 'w', 'c', 'x', 'v'].includes(tecla);
        var ferramentas = modificador && event.shiftKey && ['i', 'j', 'c'].includes(tecla);
        var navegacao = (event.altKey && ['arrowleft', 'arrowright'].includes(tecla)) || (event.ctrlKey && ['tab', 'f3'].includes(tecla));
        if (atalhos || ferramentas || navegacao || tecla === 'f12' || tecla === 'f3') event.preventDefault();
    }, true);
})();
</script>
<?php if ($ehAdmin): ?>
<script>
(function () {
    const editing = <?php echo json_encode($edicaoAvaliacao, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const panel = document.querySelector('.th-grid > aside.th-panel');
    if (!panel) return;
    panel.id = 'formulario';
    const form = panel.querySelector('form');
    if (!editing.id && editing.treinamento_id) {
        form.querySelector('[name="treinamento_id"]').value = editing.treinamento_id;
    }
    if (editing.id) {
        panel.querySelector('h2').textContent = 'Editar avaliação';
        form.querySelector('[name="treinamento_id"]').value = editing.treinamento_id;
        form.querySelector('[name="titulo"]').value = editing.titulo;
        form.querySelector('[name="descricao"]').value = editing.descricao || '';
        form.querySelector('[name="nota_minima"]').value = editing.nota_minima;
        form.querySelector('[name="max_tentativas"]').value = editing.max_tentativas;
        form.querySelector('[name="ativa"]').checked = editing.ativa === true || ['1', 't', 'true'].includes(String(editing.ativa).toLowerCase());
        const hidden = document.createElement('input');
        hidden.type = 'hidden'; hidden.name = 'editar_avaliacao_id'; hidden.value = editing.id;
        form.appendChild(hidden);
        form.querySelector('button').textContent = 'Salvar alterações';
    }
    document.querySelectorAll('.avaliacao-card').forEach(function (card) {
        const open = card.querySelector('a.th-button[href*="avaliacoes.php?id="]');
        if (!open) return;
        const id = new URL(open.href).searchParams.get('id');
        const edit = document.createElement('a');
        edit.className = 'th-button th-button-secondary';
        edit.href = 'avaliacoes.php?id=' + encodeURIComponent(id) + '&editar=' + encodeURIComponent(id) + '#formulario';
        edit.textContent = 'Editar';
        open.parentElement.insertBefore(edit, open);
    });
    if (editing.id || new URLSearchParams(location.search).has('novo')) {
        requestAnimationFrame(function () { panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    }
})();
</script>
<?php endif; ?>
</body></html>
