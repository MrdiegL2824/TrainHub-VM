<?php
declare(strict_types=1);

function trainhubCriarAvaliacaoDeMaterial(PDO $pdo, int $treinamentoId, string $titulo, array $perguntas): void
{
    $stmt = $pdo->prepare('SELECT id FROM avaliacoes WHERE treinamento_id = ? AND titulo = ? LIMIT 1');
    $stmt->execute([$treinamentoId, $titulo]);
    $avaliacaoId = (int) $stmt->fetchColumn();

    if ($avaliacaoId < 1) {
        $sql = 'INSERT INTO avaliacoes (treinamento_id, titulo, descricao, nota_minima, ativa, max_tentativas) VALUES (?, ?, ?, 6, TRUE, 3)';
        if (bancoPostgres($pdo)) {
            $sql .= ' RETURNING id';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$treinamentoId, $titulo, 'Avaliação final criada a partir dos materiais PDF vinculados aos treinamentos de Redes e Sistemas.']);
        $avaliacaoId = bancoPostgres($pdo) ? (int) $stmt->fetchColumn() : (int) $pdo->lastInsertId();
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM perguntas_avaliacao WHERE avaliacao_id = ?');
    $stmt->execute([$avaliacaoId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return;
    }

    $pdo->beginTransaction();
    try {
        $insertAlternativa = $pdo->prepare('INSERT INTO alternativas_avaliacao (pergunta_id, texto, correta, ordem) VALUES (?, ?, ?, ?)');
        foreach ($perguntas as $ordem => [$enunciado, $alternativas, $indiceCorreto]) {
            $sqlPergunta = 'INSERT INTO perguntas_avaliacao (avaliacao_id, enunciado, ordem) VALUES (?, ?, ?)';
            if (bancoPostgres($pdo)) {
                $sqlPergunta .= ' RETURNING id';
            }
            $stmtPergunta = $pdo->prepare($sqlPergunta);
            $stmtPergunta->execute([$avaliacaoId, $enunciado, $ordem + 1]);
            $perguntaId = bancoPostgres($pdo) ? (int) $stmtPergunta->fetchColumn() : (int) $pdo->lastInsertId();
            $alternativasBaralhadas = [];
            foreach ($alternativas as $indice => $texto) {
                $alternativasBaralhadas[] = ['texto' => $texto, 'correta' => $indice === $indiceCorreto];
            }
            shuffle($alternativasBaralhadas);
            foreach ($alternativasBaralhadas as $indice => $alternativa) {
                $correta = bancoPostgres($pdo)
                    ? ($alternativa['correta'] ? 'true' : 'false')
                    : ($alternativa['correta'] ? 1 : 0);
                $insertAlternativa->execute([$perguntaId, $alternativa['texto'], $correta, $indice + 1]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function trainhubGarantirAvaliacoesDosMateriais(PDO $pdo): void
{
    $questoesRedes = [
        ['Qual conjunto de dispositivos aparece no material como parte de uma rede?', ['Switch, roteador, ponto de acesso e firewall', 'Processador, memória RAM, teclado e monitor', 'Compilador, editor, navegador e planilha', 'Kernel, thread, paginação e arquivo'], 0],
        ['Quais conceitos aparecem juntos no conteúdo sobre escopo e comunicação?', ['LAN, WAN, internet e cliente-servidor', 'RAM, paginação, threads e processos', 'Máscara, kernel, firewall e arquivos', 'Ping, usuário, gateway e armazenamento'], 0],
        ['Por que o material recomenda relacionar latência com a experiência do usuário?', ['Porque maior demora na comunicação pode tornar as interações mais lentas', 'Porque latência informa o tamanho do disco', 'Porque latência substitui a necessidade de segurança', 'Porque latência indica qual usuário está conectado'], 0],
        ['Qual atividade faz parte do checklist de revisão de redes?', ['Descrever o caminho de uma requisição', 'Alterar configurações sem registrar resultados', 'Remover o gateway para testar a internet', 'Desativar o firewall antes de medir latência'], 0],
        ['Quais informações de configuração IPv4 o material recomenda identificar?', ['Endereço IP, máscara, gateway e DNS', 'Kernel, thread, processo e paginação', 'Usuário, arquivo, RAM e armazenamento', 'Switch, monitor, teclado e sistema operacional'], 0],
        ['Um teste por endereço IP funciona, mas a consulta de nome com nslookup falha. Qual hipótese deve ser investigada?', ['Resolução DNS', 'Memória virtual', 'Permissão de arquivo', 'Estado de uma thread'], 0],
        ['Qual conjunto de comandos é citado para diagnóstico de conectividade e nomes?', ['ping, tracert e nslookup', 'mkdir, chmod e grep', 'tasklist, format e compile', 'login, kernel e paginação'], 0],
        ['O que deve ser feito antes de alterar uma configuração durante o diagnóstico?', ['Registrar evidências e resultados dos testes', 'Apagar os resultados anteriores', 'Mudar vários parâmetros ao mesmo tempo', 'Concluir que toda falha é de DNS'], 0],
    ];
    $questoesSistemas = [
        ['Segundo o material, qual é a função geral do sistema operacional?', ['Intermediar o hardware e as aplicações', 'Substituir todos os dispositivos de rede', 'Armazenar apenas cópias de segurança', 'Converter toda aplicação em uma página web'], 0],
        ['Qual grupo reúne componentes citados no material?', ['Kernel, processos, usuários, arquivos e dispositivos', 'DNS, gateway, máscara, ping e tracert', 'Switch, roteador, LAN, WAN e latência', 'HTML, CSS, navegador, planilha e projetor'], 0],
        ['Qual prática corresponde ao princípio do menor privilégio mencionado no material?', ['Conceder somente as permissões necessárias para a tarefa', 'Usar uma conta privilegiada para todas as atividades', 'Compartilhar a senha administrativa com a equipe', 'Manter permissões amplas mesmo após a tarefa'], 0],
        ['Por que o material inclui atualizações entre as boas práticas?', ['Para manter o sistema corrigido e reduzir riscos conhecidos', 'Para transformar memória RAM em armazenamento persistente', 'Para substituir a autenticação de usuários', 'Para remover a necessidade de permissões'], 0],
        ['Qual alternativa distingue corretamente processo e thread?', ['Processo é uma instância de programa em execução; thread é um fluxo de execução dentro de um processo', 'Processo é um arquivo persistente; thread é um dispositivo físico', 'Processo é a memória virtual; thread é o armazenamento em disco', 'Processo e thread são nomes para o endereço IP'], 0],
        ['Qual recurso é volátil e usado durante a execução de programas?', ['Memória RAM', 'Armazenamento persistente', 'Arquivo de configuração', 'Gateway padrão'], 0],
        ['Qual conceito está associado à memória virtual no material?', ['Paginação', 'Resolução de nomes', 'Encapsulamento de rede', 'Permissão de usuário'], 0],
        ['Ao investigar lentidão, qual abordagem combina com o objetivo do material?', ['Observar indicadores básicos do sistema antes de concluir a causa', 'Aumentar permissões sem analisar o sistema', 'Alterar vários parâmetros sem registrar evidências', 'Tratar todo caso como falha de DNS'], 0],
    ];

    // A área Redes recebe uma prova para cada um de seus dois treinamentos publicados.
    $stmtRedes = $pdo->prepare(
        "SELECT t.id, t.titulo,
                SUM(CASE WHEN LOWER(COALESCE(m.arquivo, '')) LIKE ? OR LOWER(COALESCE(m.arquivo, '')) LIKE ? THEN 1 ELSE 0 END) AS materiais_redes
         FROM treinamentos t
         JOIN areas ar ON ar.id = t.area_id
         LEFT JOIN aulas a ON a.treinamento_id = t.id
         LEFT JOIN materiais m ON m.aula_id = a.id
         WHERE LOWER(ar.nome) LIKE ? AND t.status = 'publicado'
         GROUP BY t.id, t.titulo
         ORDER BY materiais_redes DESC, t.id ASC
         LIMIT 2"
    );
    $stmtRedes->execute(['%redes-conceitos-basicos.pdf%', '%redes-ipv4-diagnostico.pdf%', '%redes%']);
    foreach ($stmtRedes->fetchAll(PDO::FETCH_ASSOC) as $treinamento) {
        trainhubCriarAvaliacaoDeMaterial($pdo, (int) $treinamento['id'], mb_substr('Avaliação final - ' . $treinamento['titulo'], 0, 200), $questoesRedes);
    }

    // Os treinamentos que possuem os PDFs de Sistemas também recebem sua avaliação correspondente.
    $stmtSistemas = $pdo->prepare(
        "SELECT DISTINCT t.id, t.titulo
         FROM treinamentos t
         JOIN aulas a ON a.treinamento_id = t.id
         JOIN materiais m ON m.aula_id = a.id
         WHERE (LOWER(m.arquivo) LIKE ? OR LOWER(m.arquivo) LIKE ?) AND t.status = 'publicado'"
    );
    $stmtSistemas->execute(['%sistemas-introducao-sistemas-operacionais.pdf%', '%sistemas-processos-memoria.pdf%']);
    foreach ($stmtSistemas->fetchAll(PDO::FETCH_ASSOC) as $treinamento) {
        trainhubCriarAvaliacaoDeMaterial($pdo, (int) $treinamento['id'], mb_substr('Avaliação dos materiais - ' . $treinamento['titulo'], 0, 200), $questoesSistemas);
    }
}
