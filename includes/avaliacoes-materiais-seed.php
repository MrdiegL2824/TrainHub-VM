<?php
declare(strict_types=1);

function trainhubCriarAvaliacaoDeMaterial(PDO $pdo, int $treinamentoId, string $titulo, array $perguntas): void
{
    $stmt = $pdo->prepare(
        'SELECT av.id FROM avaliacoes av
         WHERE av.treinamento_id = ?
           AND NOT EXISTS (SELECT 1 FROM perguntas_avaliacao p WHERE p.avaliacao_id = av.id)
         ORDER BY CASE WHEN av.titulo = ? THEN 0 ELSE 1 END, av.id
         LIMIT 1'
    );
    $stmt->execute([$treinamentoId, $titulo]);
    $avaliacaoId = (int) $stmt->fetchColumn();

    if ($avaliacaoId < 1) {
        $stmt = $pdo->prepare(
            'SELECT av.id FROM avaliacoes av
             WHERE av.treinamento_id = ?
               AND EXISTS (SELECT 1 FROM perguntas_avaliacao p WHERE p.avaliacao_id = av.id)
             ORDER BY av.id LIMIT 1'
        );
        $stmt->execute([$treinamentoId]);
        if ($stmt->fetchColumn() !== false) {
            return;
        }
    }

    if ($avaliacaoId < 1) {
        $sql = 'INSERT INTO avaliacoes (treinamento_id, titulo, descricao, nota_minima, ativa, max_tentativas) VALUES (?, ?, ?, 7, TRUE, 1)';
        if (bancoPostgres($pdo)) {
            $sql .= ' RETURNING id';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$treinamentoId, $titulo, 'Avaliação final baseada nos materiais de estudo deste curso.']);
        $avaliacaoId = bancoPostgres($pdo) ? (int) $stmt->fetchColumn() : (int) $pdo->lastInsertId();
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM perguntas_avaliacao WHERE avaliacao_id = ?');
    $stmt->execute([$avaliacaoId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return;
    }

    $stmt = $pdo->prepare('UPDATE avaliacoes SET titulo = ?, descricao = ?, nota_minima = 7, ativa = TRUE, max_tentativas = 1, atualizado_em = CURRENT_TIMESTAMP WHERE id = ?');
    $stmt->execute([$titulo, 'Avaliação final baseada nos materiais de estudo deste curso.', $avaliacaoId]);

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
    $questoesRedesBasicas = [
        ['Qual é a principal função de um switch em uma rede local?', ['Encaminhar quadros entre dispositivos da LAN usando endereços MAC', 'Traduzir nomes de domínio em endereços IP', 'Atribuir automaticamente endereços IP aos clientes', 'Conectar redes diferentes usando exclusivamente endereços DNS'], 0],
        ['Qual alternativa diferencia corretamente LAN e WAN?', ['LAN atende uma área local; WAN interliga redes em áreas geográficas maiores', 'LAN é sempre sem fio; WAN é sempre cabeada', 'LAN usa IPv4; WAN usa somente IPv6', 'LAN conecta apenas servidores; WAN conecta apenas clientes'], 0],
        ['Qual é o papel típico de um roteador?', ['Encaminhar pacotes entre redes IP diferentes', 'Armazenar arquivos compartilhados para todos os usuários', 'Converter endereços MAC em nomes de domínio', 'Substituir os pontos de acesso sem fio'], 0],
        ['Para que serve um ponto de acesso sem fio?', ['Conectar dispositivos Wi-Fi à rede local', 'Distribuir nomes DNS autoritativos', 'Substituir a máscara de sub-rede', 'Medir o espaço livre em disco'], 0],
        ['O que o serviço DHCP normalmente fornece a um cliente?', ['Configuração IP, como endereço, máscara, gateway e DNS', 'Uma rota física permanente entre continentes', 'A senha do roteador e a chave privada do servidor', 'Uma lista de endereços MAC bloqueados'], 0],
        ['Qual é a função principal do DNS?', ['Resolver nomes de domínio para endereços IP', 'Encaminhar quadros Ethernet com base em endereços MAC', 'Criptografar todo o tráfego da rede local', 'Atribuir portas USB aos computadores'], 0],
        ['O que a latência representa em uma comunicação de rede?', ['O tempo que os dados levam para percorrer o caminho entre origem e destino', 'A quantidade total de arquivos armazenados no servidor', 'O número de dispositivos conectados ao switch', 'A velocidade de rotação do disco rígido'], 0],
        ['Em uma arquitetura cliente-servidor, como ocorre a comunicação?', ['O cliente envia uma solicitação e o servidor processa e responde', 'O servidor solicita que cada cliente encaminhe quadros MAC', 'O cliente substitui o roteador e define rotas globais', 'Os dois equipamentos só se comunicam por Bluetooth'], 0],
    ];
    $questoesIPv4 = [
        ['Quantos bits formam um endereço IPv4?', ['32 bits', '16 bits', '48 bits', '128 bits'], 0],
        ['Qual máscara corresponde ao prefixo IPv4 /24?', ['255.255.255.0', '255.255.0.0', '255.0.0.0', '255.255.255.128'], 0],
        ['Em uma rede IPv4, para que serve a máscara de sub-rede?', ['Separar a parte que identifica a rede da parte que identifica o host', 'Indicar o endereço físico MAC da placa', 'Definir o nome DNS do computador', 'Criptografar pacotes antes do roteamento'], 0],
        ['Quando um host precisa enviar dados para outra rede, qual configuração indica o próximo salto local?', ['Gateway padrão', 'Servidor DNS secundário', 'Endereço de loopback', 'Máscara de broadcast'], 0],
        ['Dois computadores estão na mesma sub-rede quando, usando o mesmo prefixo, o que coincide?', ['A parte de rede calculada a partir do endereço e da máscara', 'O endereço MAC completo', 'O último octeto do endereço obrigatoriamente', 'O nome do servidor DNS'], 0],
        ['O comando ping é útil principalmente para verificar o quê?', ['Alcance e tempo de resposta de um destino IP', 'Conteúdo de uma tabela DNS autoritativa', 'Quantidade de memória RAM livre', 'Lista de usuários autenticados no sistema'], 0],
        ['O que uma ferramenta de traceroute/tracert ajuda a identificar?', ['Os saltos de roteamento percorridos até um destino', 'A senha usada pelo ponto de acesso', 'A máscara aplicada pelo servidor DHCP', 'Os arquivos transferidos pelo DNS'], 0],
        ['O acesso a um servidor pelo endereço IP funciona, mas pelo nome falha. Qual serviço deve ser investigado primeiro?', ['DNS', 'DHCP', 'NTP', 'SSH'], 0],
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
                SUM(CASE WHEN LOWER(COALESCE(m.arquivo, '')) LIKE ? THEN 1 ELSE 0 END) AS materiais_basicos,
                SUM(CASE WHEN LOWER(COALESCE(m.arquivo, '')) LIKE ? THEN 1 ELSE 0 END) AS materiais_ipv4
         FROM treinamentos t
         JOIN areas ar ON ar.id = t.area_id
         LEFT JOIN aulas a ON a.treinamento_id = t.id
         LEFT JOIN materiais m ON m.aula_id = a.id
         WHERE LOWER(ar.nome) LIKE ? AND t.status = 'publicado'
         GROUP BY t.id, t.titulo
         HAVING SUM(CASE WHEN LOWER(COALESCE(m.arquivo, '')) LIKE ? OR LOWER(COALESCE(m.arquivo, '')) LIKE ? THEN 1 ELSE 0 END) > 0
         ORDER BY COUNT(m.id) DESC, t.id ASC
         LIMIT 2"
    );
    $stmtRedes->execute(['%redes-conceitos-basicos.pdf%', '%redes-ipv4-diagnostico.pdf%', '%redes%', '%redes-conceitos-basicos.pdf%', '%redes-ipv4-diagnostico.pdf%']);
    foreach ($stmtRedes->fetchAll(PDO::FETCH_ASSOC) as $treinamento) {
        $questoes = (int) $treinamento['materiais_ipv4'] > (int) $treinamento['materiais_basicos'] ? $questoesIPv4 : $questoesRedesBasicas;
        trainhubCriarAvaliacaoDeMaterial($pdo, (int) $treinamento['id'], mb_substr('Avaliação final - ' . $treinamento['titulo'], 0, 200), $questoes);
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
