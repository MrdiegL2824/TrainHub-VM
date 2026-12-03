<?php
declare(strict_types=1);

require_once 'config.php';
exigirLogin();

$stmt = $pdo->prepare('SELECT nome, email FROM usuarios WHERE id = ? LIMIT 1');
$stmt->execute([(int) $_SESSION['usuario_id']]);
$usuario = $stmt->fetch() ?: ['nome' => 'Usuário', 'email' => ''];
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TrainHub - Configurações</title>
    <link rel="stylesheet" href="css/app.css?v=1.0">
    <style>
        .configuracoes-shell{max-width:900px}
        .configuracoes-card{display:grid;gap:16px}
        .configuracoes-identidade{display:flex;align-items:center;gap:14px}
        .configuracoes-icone{width:44px;height:44px;display:grid;place-items:center;border-radius:12px;background:var(--th-card-2);color:var(--th-blue)}
        .configuracoes-icone svg{width:23px;height:23px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .configuracoes-identidade h2,.configuracoes-identidade p{margin:0}
        .configuracoes-identidade p,.configuracoes-ajuda{color:var(--th-muted)}
        .configuracoes-temas{display:flex;flex-wrap:wrap;gap:10px}
        .configuracoes-temas button{min-width:150px}
        @media(max-width:520px){.configuracoes-temas button{flex:1}}
    </style>
</head>
<body>
<header class="th-topbar">
    <a class="th-logo" href="inicio.php" aria-label="TrainHub - início"><img src="assets/logo.png" alt="TrainHub"></a>
    <a class="th-avatar" href="perfil.php" aria-label="Abrir menu da conta">●</a>
</header>
<main class="th-shell configuracoes-shell">
    <a class="th-back" href="inicio.php" aria-label="Voltar ao início">←</a>
    <div class="th-heading"><div><h1>Configurações</h1><p>Preferências da sua conta e aparência do TrainHub.</p></div></div>
    <section class="th-panel configuracoes-card" aria-labelledby="aparencia-titulo">
        <div class="configuracoes-identidade">
            <span class="configuracoes-icone" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 0 0 18V3Z"/></svg></span>
            <div><h2 id="aparencia-titulo">Aparência</h2><p>Escolha como o TrainHub aparece neste dispositivo.</p></div>
        </div>
        <div class="configuracoes-temas" role="group" aria-label="Escolher tema">
            <button class="th-button th-button-secondary" type="button" data-tema="light">☀ Tema claro</button>
            <button class="th-button th-button-secondary" type="button" data-tema="dark">☾ Tema escuro</button>
        </div>
        <p class="configuracoes-ajuda">A preferência fica salva neste navegador e é aplicada às páginas do TrainHub.</p>
    </section>
    <section class="th-panel configuracoes-card" style="margin-top:18px" aria-labelledby="conta-titulo">
        <div class="configuracoes-identidade">
            <span class="configuracoes-icone" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span>
            <div><h2 id="conta-titulo">Sua conta</h2><p><?php echo esc($usuario['nome']); ?> · <?php echo esc($usuario['email']); ?></p></div>
        </div>
        <a class="th-button" href="perfil.php">Gerenciar perfil e senha</a>
    </section>
</main>
<script>
document.querySelectorAll('[data-tema]').forEach(function(botao){
    botao.addEventListener('click',function(){
        var tema=botao.dataset.tema;
        if(document.documentElement.dataset.theme!==tema){
            var alternador=document.getElementById('trainhub-theme-toggle');
            if(alternador) alternador.click();
            else {document.documentElement.dataset.theme=tema;try{localStorage.setItem('trainhub-theme',tema);}catch(error){}}
        }
    });
});
</script>
</body>
</html>
