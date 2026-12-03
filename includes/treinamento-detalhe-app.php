<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';
exigirLogin();

$id = max(0, (int) ($_GET['id'] ?? 0));
$usuarioId = (int) $_SESSION['usuario_id'];
$stmt = $pdo->prepare('SELECT t.*, a.nome AS area_nome, u.nome AS criador_nome FROM treinamentos t JOIN areas a ON a.id=t.area_id LEFT JOIN usuarios u ON u.id=t.criado_por WHERE t.id=?');
$stmt->execute([$id]);
$treinamento = $stmt->fetch();
if (!$treinamento || (!temPerfil('admin') && $treinamento['status'] !== 'publicado')) {
    http_response_code(404);
    exit('Treinamento não encontrado.');
}
if (!temPerfil('admin')) {
    garantirMatriculasPublicadas($pdo, $usuarioId);
}

$sqlAulas = 'SELECT a.id, a.titulo, a.objetivo, a.ordem, a.duracao_min, a.status, COUNT(DISTINCT m.id) AS total_materiais, MAX(CASE WHEN p.concluida=TRUE THEN 1 ELSE 0 END) AS concluida FROM aulas a LEFT JOIN progresso_aulas p ON p.aula_id=a.id AND p.usuario_id=? LEFT JOIN materiais m ON m.aula_id=a.id WHERE a.treinamento_id=?';
if (!temPerfil('admin')) {
    $sqlAulas .= " AND a.status='publicado'";
}
$sqlAulas .= ' GROUP BY a.id, a.titulo, a.objetivo, a.ordem, a.duracao_min, a.status ORDER BY a.ordem, a.id';
$stmt = $pdo->prepare($sqlAulas);
$stmt->execute([$usuarioId, $id]);
$aulas = $stmt->fetchAll();

$total = 0;
$concluidas = 0;
foreach ($aulas as $aula) {
    if ($aula['status'] === 'publicado') {
        $total++;
        $concluidas += valorBooleano($aula['concluida']) ? 1 : 0;
    }
}
$percentual = $total ? min(100, (int) round($concluidas / $total * 100)) : 0;
$avaliacaoLiberada = $total > 0 && $concluidas >= $total;
$continuarId = 0;
$stmt = $pdo->prepare('SELECT ultima_aula_id FROM matriculas WHERE usuario_id=? AND treinamento_id=? LIMIT 1');
$stmt->execute([$usuarioId, $id]);
$continuarId = (int) ($stmt->fetchColumn() ?: 0);
if ($continuarId < 1) {
    foreach ($aulas as $aula) {
        if ($aula['status'] === 'publicado' && !valorBooleano($aula['concluida'])) {
            $continuarId = (int) $aula['id'];
            break;
        }
    }
}
if ($continuarId < 1 && $aulas) {
    $continuarId = (int) $aulas[0]['id'];
}
$formatarData = static function (?string $valor): string {
    return $valor ? date('d/m/Y', strtotime($valor)) : 'A definir';
};
$stmt = $pdo->prepare('SELECT id, titulo, nota_minima FROM avaliacoes WHERE treinamento_id=? AND ativa=TRUE ORDER BY criado_em LIMIT 1');
$stmt->execute([$id]);
$avaliacoes = $stmt->fetchAll();
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?php echo esc($treinamento['titulo']); ?> - TrainHub</title><link rel="stylesheet" href="css/app.css?v=1.0">
    <style>
        .curso-hero{display:grid;grid-template-columns:minmax(0,1fr) 270px;gap:22px}.curso-intro{padding:28px}.curso-intro h1{margin:10px 0 12px;font-size:clamp(28px,4vw,43px)}.curso-descricao{max-width:860px;color:var(--th-muted);font-size:17px;line-height:1.65}.curso-info{display:flex;flex-wrap:wrap;gap:9px;margin:21px 0}.curso-datas{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px;margin:20px 0;padding:17px;border-radius:10px;background:var(--th-card)}.curso-datas strong{display:block;margin-bottom:5px}.curso-progresso{display:grid;place-items:center;align-content:center;gap:10px;padding:24px;text-align:center;background:var(--th-card)}.curso-progresso h2{margin:0;font-size:20px}.curso-progresso p{margin:0;color:var(--th-muted)}.progresso-circular{--percent:0%;width:155px;height:155px;display:grid;place-items:center;border-radius:50%;background:conic-gradient(#315fe6 var(--percent),#647087 0);position:relative}.progresso-circular:after{content:'';position:absolute;inset:13px;border-radius:50%;background:var(--th-card)}.progresso-circular strong{position:relative;z-index:1;font-size:34px}.curso-unidades{margin-top:22px}.aula-linha{display:grid;grid-template-columns:38px minmax(0,1fr) auto;gap:13px;align-items:center}.aula-numero{width:36px;height:36px;display:grid;place-items:center;border-radius:50%;background:var(--th-card-2);font-weight:700}.aula-linha.concluida .aula-numero{background:#1d704d}.aula-linha h3{margin:0 0 5px}.avaliacoes-lista{margin-top:22px}.th-button-continue{margin-top:4px}.prova-overlay{position:fixed;inset:0;z-index:99999;overflow:auto;padding:clamp(16px,4vw,48px);background:var(--th-bg,#273143);color:var(--th-text,#eef2fb)}.prova-overlay[hidden],.prova-overlay [hidden]{display:none!important}.prova-conteudo{width:min(900px,100%);margin:0 auto}.prova-topo{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:22px}.prova-questoes{display:grid;gap:14px}.prova-questao{padding:18px;border:2px solid transparent;border-radius:12px;background:var(--th-panel,#3a4356)}.prova-questao h3{margin:0 0 12px}.prova-questao.sem-resposta{border-color:#ef4444;box-shadow:0 0 0 1px rgba(239,68,68,.32)}.prova-questao.sem-resposta h3,.prova-questao.sem-resposta .prova-opcao{color:#ff7777}.prova-questao.sem-resposta input{accent-color:#ef4444;outline:1px solid #ef4444}.prova-opcao{display:flex;gap:10px;align-items:flex-start;margin:10px 0}.prova-opcao input{margin-top:4px}.prova-rodape{display:flex;justify-content:flex-end;gap:12px;padding:16px 0}.prova-status-respostas{margin:0 auto 0 0;align-self:center;color:var(--th-muted,#c5cee0)}.prova-erro{color:#ff6b6b;font-weight:700}.prova-confirmacao{position:fixed;top:18px;right:18px;z-index:100001;width:min(360px,calc(100vw - 32px));padding:20px;border:1px solid rgba(255,255,255,.14);border-radius:14px;background:var(--th-panel,#3a4356);color:var(--th-text,#eef2fb);box-shadow:0 14px 44px rgba(0,0,0,.34)}.prova-confirmacao h2{margin:0 0 8px;font-size:19px}.prova-confirmacao p{margin:0 0 18px;color:var(--th-muted,#c5cee0);line-height:1.45}.prova-confirmacao-acoes{display:flex;justify-content:flex-end;gap:9px}.prova-confirmacao .th-button-secondary{background:var(--th-card,#273143)}.prova-resultado{text-align:center;padding:30px;border-radius:14px;background:var(--th-panel,#3a4356)}.prova-resultado strong{display:block;font-size:clamp(40px,9vw,72px)}@media(max-width:800px){.curso-hero{grid-template-columns:1fr}.curso-progresso{min-height:260px}.aula-linha{grid-template-columns:36px minmax(0,1fr)}}@media(max-width:560px){.curso-intro{padding:21px}.curso-datas{grid-template-columns:1fr}.aula-linha{align-items:start}.aula-linha .th-button{grid-column:2;justify-self:start}.prova-topo{align-items:flex-start;flex-direction:column}.prova-confirmacao{top:10px;right:10px}.prova-rodape{align-items:flex-start;flex-direction:column}.prova-status-respostas{margin:0}}
    </style>
</head>
<body>
<header class="th-topbar"><a class="th-logo" href="inicio.php"><img src="assets/logo.png" alt="TrainHub"></a><a class="th-avatar" href="perfil.php" aria-label="Perfil">●</a></header>
<main class="th-shell">
    <a class="th-back" href="<?php echo temPerfil('admin') ? 'treinamentos.php' : 'inicio.php'; ?>" aria-label="Voltar">←</a>
    <section class="curso-hero">
        <article class="th-panel curso-intro">
            <span class="th-badge"><?php echo esc($treinamento['area_nome']); ?></span>
            <h1><?php echo esc($treinamento['titulo']); ?></h1>
            <p class="curso-descricao"><?php echo esc($treinamento['descricao'] ?: 'Este treinamento ainda não possui descrição.'); ?></p>
            <div class="curso-info"><span class="th-badge"><?php echo esc($treinamento['carga_horaria']); ?> horas</span><span class="th-badge <?php echo $treinamento['status'] === 'publicado' ? 'th-badge-success' : 'th-badge-warning'; ?>"><?php echo esc($treinamento['status']); ?></span><span class="th-badge"><?php echo $concluidas; ?> de <?php echo $total; ?> aulas</span></div>
            <div class="curso-datas"><div><strong>Começa em</strong><span><?php echo esc($formatarData($treinamento['data_inicio'] ?? null)); ?></span></div><div><strong>Termina em</strong><span><?php echo esc($formatarData($treinamento['data_fim'] ?? null)); ?></span></div></div>
            <?php if ($continuarId > 0): ?><a class="th-button th-button-continue" href="aula-template.php?id=<?php echo $continuarId; ?>">Continuar de onde parou →</a><?php endif; ?>
        </article>
        <aside class="th-panel curso-progresso">
            <h2>Meu progresso no curso</h2><p><?php echo $concluidas; ?> de <?php echo $total; ?> aulas completas</p>
            <div class="progresso-circular" style="--percent:<?php echo $percentual; ?>%"><strong><?php echo $percentual; ?>%</strong></div>
        </aside>
    </section>
    <section class="th-panel curso-unidades">
        <div class="th-card-row"><div><h2>Aulas do curso</h2><p class="th-meta">Cada aula pode incluir materiais de apoio e acompanhar o progresso do aluno.</p></div><?php if (temPerfil('admin')): ?><a class="th-button" href="aulas.php?treinamento_id=<?php echo $id; ?>&novo=1">+ Cadastrar aula</a><?php endif; ?></div>
        <div class="th-list" style="margin-top:14px">
            <?php if (!$aulas): ?><p class="th-empty">Nenhuma aula disponível neste treinamento.</p><?php endif; ?>
            <?php foreach ($aulas as $aula): $feita = valorBooleano($aula['concluida']); ?>
                <article class="th-card aula-linha <?php echo $feita ? 'concluida' : ''; ?>"><span class="aula-numero"><?php echo $feita ? '✓' : (int) $aula['ordem']; ?></span><div><h3><?php echo esc($aula['titulo']); ?></h3><p class="th-meta"><?php echo esc($aula['objetivo'] ?: 'Conteúdo disponível para estudo.'); ?> · <?php echo (int) $aula['duracao_min']; ?> min · <?php echo (int) $aula['total_materiais']; ?> material(is)</p></div><a class="th-button" href="aula-template.php?id=<?php echo (int) $aula['id']; ?>"><?php echo $feita ? 'Revisar' : 'Estudar'; ?> →</a></article>
            <?php endforeach; ?>
            <?php if (!temPerfil('admin')): foreach ($avaliacoes as $avaliacao): ?>
                <article id="avaliacao" class="th-card aula-linha avaliacao-final"><span class="aula-numero" aria-hidden="true">✓</span><div><h3><?php echo esc($avaliacao['titulo']); ?></h3><p class="th-meta">Avaliação final do curso · Nota mínima <?php echo esc($avaliacao['nota_minima']); ?></p></div><?php if ($avaliacaoLiberada): ?><button class="th-button" type="button" data-iniciar-avaliacao="<?php echo (int) $avaliacao['id']; ?>" data-titulo-avaliacao="<?php echo esc($avaliacao['titulo']); ?>">Iniciar avaliação →</button><?php else: ?><span class="th-badge th-badge-warning"><?php echo $total > 0 ? 'Conclua as aulas para liberar (' . $concluidas . '/' . $total . ')' : 'Cadastre aulas para liberar'; ?></span><?php endif; ?></article>
            <?php endforeach; endif; ?>
        </div>
    </section>
    <?php if (temPerfil('admin')): ?>
    <section class="th-panel avaliacoes-lista">
        <div class="th-card-row"><h2>Avaliações do curso</h2><div class="th-actions"><a class="th-button th-button-secondary" href="avaliacoes.php?treinamento_id=<?php echo $id; ?>">Gerenciar</a><a class="th-button" href="avaliacoes.php?treinamento_id=<?php echo $id; ?>&novo=1#formulario">+ Criar avaliação</a></div></div>
        <?php if (!$avaliacoes): ?><p class="th-meta">Nenhuma avaliação disponível.</p><?php else: ?><div class="th-list" style="margin-top:12px"><?php foreach ($avaliacoes as $avaliacao): ?><div class="th-card th-card-row"><span><strong><?php echo esc($avaliacao['titulo']); ?></strong><small class="th-meta">Nota mínima <?php echo esc($avaliacao['nota_minima']); ?></small></span><a class="th-button" href="avaliacoes.php?id=<?php echo (int) $avaliacao['id']; ?>">Responder</a></div><?php endforeach; ?></div><?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<?php if (!temPerfil('admin') && $avaliacoes): ?>
<section id="prova-overlay" class="prova-overlay" hidden aria-label="Avaliação em andamento" aria-live="polite"><aside id="prova-confirmacao" class="prova-confirmacao" role="dialog" aria-modal="false" aria-labelledby="prova-confirmacao-titulo" hidden><h2 id="prova-confirmacao-titulo">Finalizar avaliação?</h2><p>Depois de finalizar, não será possível alterar suas respostas.</p><div class="prova-confirmacao-acoes"><button id="prova-continuar" class="th-button th-button-secondary" type="button">Continuar respondendo</button><button id="prova-confirmar-finalizar" class="th-button" type="button">Finalizar</button></div></aside><div class="prova-conteudo"><div class="prova-topo"><div><span class="th-badge">Avaliação monitorada</span><h1 id="prova-titulo"></h1><p>Responda todas as questões e finalize para ver sua pontuação.</p></div><button id="prova-retomar" class="th-button" type="button" hidden>Voltar à avaliação</button></div><p id="prova-erro" class="prova-erro" role="alert" hidden></p><form id="prova-form" novalidate><input type="hidden" name="csrf_token" value="<?php echo esc(csrfToken()); ?>"><input type="hidden" name="tentativa_id" id="prova-tentativa"><div id="prova-questoes" class="prova-questoes"></div><div class="prova-rodape"><p id="prova-status-respostas" class="prova-status-respostas">Responda todas as questões para habilitar.</p><button id="prova-finalizar" class="th-button" type="submit" disabled>Finalizar avaliação</button></div></form><div id="prova-resultado" class="prova-resultado" hidden></div></div></section>
<script>
(function(){
    const botoes=document.querySelectorAll('[data-iniciar-avaliacao]');if(!botoes.length)return;
    const overlay=document.getElementById('prova-overlay'),form=document.getElementById('prova-form'),questoes=document.getElementById('prova-questoes'),titulo=document.getElementById('prova-titulo'),erro=document.getElementById('prova-erro'),tentativa=document.getElementById('prova-tentativa'),retomar=document.getElementById('prova-retomar'),resultado=document.getElementById('prova-resultado'),confirmacao=document.getElementById('prova-confirmacao'),continuar=document.getElementById('prova-continuar'),confirmarFinalizar=document.getElementById('prova-confirmar-finalizar'),statusRespostas=document.getElementById('prova-status-respostas');
    let ativa=false,finalizada=false,ocultacaoEm=0;
    function evento(tipo){if(!ativa)return;const dados=new URLSearchParams({acao:'evento',csrf_token:form.elements.csrf_token.value,tentativa_id:tentativa.value,tipo});if(navigator.sendBeacon)navigator.sendBeacon('api/avaliacao-protegida.php',dados);else fetch('api/avaliacao-protegida.php',{method:'POST',body:dados,credentials:'same-origin',keepalive:true}).catch(()=>{});}
    function mostrarErro(texto){erro.textContent=texto;erro.hidden=false;}
    function atualizarEstadoFinalizar(){const pendentes=[...questoes.querySelectorAll('.prova-questao')].some(bloco=>!bloco.querySelector('input[type="radio"]:checked'));form.querySelector('[type=submit]').disabled=pendentes;statusRespostas.hidden=!pendentes;}
    function montarQuestoes(lista){questoes.replaceChildren();lista.forEach((q,i)=>{const bloco=document.createElement('fieldset');bloco.className='prova-questao';const tituloQ=document.createElement('h3');tituloQ.textContent=(i+1)+'. '+q.enunciado;bloco.appendChild(tituloQ);q.alternativas.forEach(a=>{const label=document.createElement('label');label.className='prova-opcao';const input=document.createElement('input');input.type='radio';input.name='respostas['+q.id+']';input.value=String(a.id);input.required=true;const texto=document.createElement('span');texto.textContent=a.texto;label.append(input,texto);bloco.appendChild(label);});questoes.appendChild(bloco);});atualizarEstadoFinalizar();}
    function destacarPendentes(pendentes){questoes.querySelectorAll('.prova-questao').forEach(bloco=>bloco.classList.remove('sem-resposta'));pendentes.forEach(bloco=>{bloco.classList.add('sem-resposta');window.setTimeout(()=>bloco.classList.remove('sem-resposta'),2000);});}
    async function iniciar(botao){erro.hidden=true;botao.disabled=true;overlay.hidden=false;titulo.textContent=botao.dataset.tituloAvaliacao||'Avaliação';let fullscreenPromise;if(document.documentElement.requestFullscreen){try{fullscreenPromise=document.documentElement.requestFullscreen();}catch(e){fullscreenPromise=Promise.reject(e);}}else{mostrarErro('Este navegador não oferece tela cheia. Atualize o navegador para iniciar a avaliação.');botao.disabled=false;return;}try{await fullscreenPromise;const resposta=await fetch('api/avaliacao-protegida.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:new URLSearchParams({acao:'iniciar',csrf_token:form.elements.csrf_token.value,avaliacao_id:botao.dataset.iniciarAvaliacao})});const dados=await resposta.json();if(!resposta.ok||!dados.ok)throw new Error(dados.erro||'Não foi possível iniciar a avaliação.');tentativa.value=String(dados.tentativa_id);montarQuestoes(dados.questoes||[]);ativa=true;document.body.classList.add('prova-em-andamento');if(!document.fullscreenElement){evento('saiu_tela_cheia');retomar.hidden=false;form.hidden=true;}else{form.hidden=false;questoes.querySelector('input')?.focus();}}catch(e){overlay.hidden=true;if(document.fullscreenElement)await document.exitFullscreen().catch(()=>{});mostrarErro(e.message||'Falha ao abrir a avaliação.');window.alert(e.message||'Falha ao abrir a avaliação.');}finally{botao.disabled=false;}}
    botoes.forEach(botao=>botao.addEventListener('click',()=>iniciar(botao)));
    retomar.addEventListener('click',()=>document.documentElement.requestFullscreen().then(()=>{retomar.hidden=true;form.hidden=false;}).catch(()=>mostrarErro('Permita a tela cheia para continuar.')));
    document.addEventListener('fullscreenchange',()=>{if(!ativa||finalizada||document.fullscreenElement)return;evento('saiu_tela_cheia');form.hidden=true;retomar.hidden=false;});
    document.addEventListener('visibilitychange',()=>{if(ativa&&document.hidden&&Date.now()-ocultacaoEm>1500){ocultacaoEm=Date.now();evento('aba_oculta');}});
    window.addEventListener('pagehide',()=>{if(ativa&&!finalizada)evento('fechou_pagina');});
    window.addEventListener('beforeunload',e=>{if(ativa&&!finalizada){e.preventDefault();e.returnValue='';}});
    ['contextmenu','copy','cut','paste','dragstart'].forEach(tipo=>document.addEventListener(tipo,e=>{if(ativa)e.preventDefault();},true));
    document.addEventListener('keydown',e=>{if(!ativa)return;const tecla=e.key.toLowerCase(),mod=e.ctrlKey||e.metaKey;const bloquear=(mod&&['f','g','h','j','p','q','s','u','w','c','x','v'].includes(tecla))||(mod&&e.shiftKey&&['i','j','c'].includes(tecla))||(e.altKey&&['arrowleft','arrowright'].includes(tecla))||(e.ctrlKey&&['tab','f3'].includes(tecla))||tecla==='f12'||tecla==='f3';if(bloquear)e.preventDefault();},true);
    continuar.addEventListener('click',()=>{confirmacao.hidden=true;form.querySelector('[type=submit]').focus();});
    confirmarFinalizar.addEventListener('click',async()=>{confirmacao.hidden=true;erro.hidden=true;const pendentes=[...questoes.querySelectorAll('.prova-questao')].filter(bloco=>!bloco.querySelector('input[type="radio"]:checked'));if(pendentes.length){destacarPendentes(pendentes);mostrarErro('Responda todas as questões para finalizar.');window.setTimeout(()=>{erro.hidden=true;},2000);pendentes[0].scrollIntoView({behavior:'smooth',block:'center'});pendentes[0].querySelector('input')?.focus();return;}if(!document.fullscreenElement){mostrarErro('Retorne à tela cheia antes de finalizar.');return;}const botao=form.querySelector('[type=submit]');botao.disabled=true;const dados=new URLSearchParams(new FormData(form));dados.set('acao','finalizar');try{const resposta=await fetch('api/avaliacao-protegida.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:dados});const retorno=await resposta.json();if(!resposta.ok||!retorno.ok)throw new Error(retorno.erro||'Não foi possível finalizar.');finalizada=true;ativa=false;form.hidden=true;resultado.hidden=false;resultado.innerHTML='';const nota=document.createElement('strong');nota.textContent=Number(retorno.nota).toLocaleString('pt-BR',{minimumFractionDigits:1,maximumFractionDigits:2});const p=document.createElement('p');p.textContent=retorno.acertos+' de '+retorno.total+' respostas corretas';const status=document.createElement('p');status.textContent=retorno.aprovado?'Aprovado':'Não atingiu a nota mínima';resultado.append(nota,p,status);if(document.fullscreenElement)await document.exitFullscreen().catch(()=>{});const voltar=document.createElement('a');voltar.className='th-button';voltar.href='treinamento-detalhe.php?id=<?php echo $id; ?>';voltar.textContent='Voltar ao treinamento';resultado.appendChild(voltar);}catch(falha){mostrarErro(falha.message||'Falha ao finalizar.');botao.disabled=false;}});
    questoes.addEventListener('change',e=>{const bloco=e.target.closest('.prova-questao');if(bloco&&e.target.checked)bloco.classList.remove('sem-resposta');if(!questoes.querySelector('.prova-questao.sem-resposta'))erro.hidden=true;atualizarEstadoFinalizar();});
    form.addEventListener('submit',e=>{e.preventDefault();if([...questoes.querySelectorAll('.prova-questao')].some(bloco=>!bloco.querySelector('input[type="radio"]:checked'))){return;}confirmacao.hidden=false;confirmarFinalizar.focus();});
    questoes.addEventListener('change',()=>{const pendentes=[...questoes.querySelectorAll('.prova-questao')].some(bloco=>!bloco.querySelector('input[type="radio"]:checked'));form.querySelector('[type=submit]').disabled=pendentes;statusRespostas.hidden=!pendentes;});
})();
</script>
<?php endif; ?>
</body>
</html>
