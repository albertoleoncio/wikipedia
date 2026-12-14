# albertoleoncio/wikipedia

[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=albertoleoncio_wikipedia&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=albertoleoncio_wikipedia)

Scripts para alguns bots da Wikipédia, dentre outras coisas.

## Requisitos de execução

Para formatar datas localizadas no PHP 8.4, habilite a extensão `intl`.

## Execuções no Toolforge

Os scripts de bot cadastrados em `bin/job-monitor.php` só aceitam execução por PHP CLI; acessá-los diretamente pela web retorna 404. Execute-os pelo lançador, que grava o resultado e a saída de cada execução em `$HOME/.alberobot-runs`, fora da área pública do site:

```sh
php public_html/bin/run-job.php blockrequest
```

Os horários informados estão em `jobs.yaml`, com `emails: onfailure` para manter notificações de falha. `blockcatch.php` não foi agendado porque não foi fornecida uma frequência. Depois de preparar o Toolforge, carregue com `toolforge jobs load jobs.yaml`. As expressões cron foram copiadas literalmente; confira o fuso horário e desative os agendamentos antigos no cron-job.org antes de ativar os novos para evitar execuções duplicadas. Consulte [Running jobs](https://wikitech.wikimedia.org/wiki/Help:Toolforge/Running_jobs) para as opções atualizadas.

O painel público único fica em `jobs.php` e é somente leitura, para que qualquer pessoa possa acompanhar o bot. O serviço web e os jobs precisam compartilhar o mesmo diretório de histórico. Por padrão, ambos usam `$HOME/.alberobot-runs`; defina `ALBEROBOT_RUNS_DIR` nos dois serviços se os diretórios home forem diferentes. O painel mostra até 50 execuções e os últimos 64 KiB de cada log. As linhas seguem o formato `data/hora [NÍVEL] mensagem`; cada bot registra um resumo com contagens e resultado, e alguns também identificam as páginas afetadas. As saídas dos scripts (stdout/stderr) são gravadas sob o nível `SCRIPT`. `potd.php` está listado no agendamento, mas o código que publicaria a imagem do dia permanece desativado e o log informa que nenhuma ação foi realizada. Como os logs são públicos, não registre neles senhas, tokens ou outras informações privadas.

A aba **Diagnóstico detalhado** calcula uma visão atual do trabalho sob demanda, sem executar as ações do job agendado. Há diagnósticos para as tarefas listadas no painel: eles apresentam o estado encontrado, os critérios relevantes e, quando aplicável, as ações que o bot faria. As consultas são somente leitura; não publicam, editam, bloqueiam, enviam mensagens nem notificações. Para evitar consultas excessivas, algumas listas exibem apenas uma amostra limitada, indicada no próprio resumo. O diagnóstico de `cleanupusercategories.php` também depende do acesso da aplicação web à réplica do Toolforge. `blockcatch` aparece como indisponível porque o arquivo `blockcatch.php` não está presente nesta revisão do repositório.

Mantenha o arquivo `credenciais.php` e os demais segredos necessários no local privado esperado pelos scripts; não os inclua no repositório. `blockcatch.php` também cria `cookie.inc` no diretório de trabalho e não deve ser executado simultaneamente com outra instância.

## Usuários

Operador dos bots: https://pt.wikipedia.org/wiki/Usuário:Albertoleoncio

Bots:

- https://pt.wikipedia.org/wiki/User:AlbeROBOT
- https://pt.wikipedia.org/wiki/User:SabiaQueBot
- https://pt.wikipedia.org/wiki/User:EventosAtuaisBot
- https://pt.wikipedia.org/wiki/User:BloqBot

## Bots

### BloqBot

- blockbadnames.php - Fechador de pedidos de bloqueios por nome impróprio onde a conta já está bloqueada.
- blockcatch.php - Script monitorador de atividade de edições de IP, criado para caso o filtro deixe de funcionar.
- blockrequest.php - Fechador de pedidos de bloqueios por vandalismo onde a conta já está bloqueada.
- blockreverts.php - Anotador de usuários autorrevisores que tiveram suas edições revertidas.
- blockrollback.php - Notificador de incidentes onde reversores efetuaram bloqueios inadequados.
- blockprotect.php - Fecha pedidos de proteção de páginas já cumpridos.

### SabiaQueBot

- sabiaque.php - Realiza procedimentos de atualização da seção "Sabia que".

### EventosAtuaisBot

- eatuais.php - Realiza procedimentos de atualização da seção "Eventos atuais".

### AlbeROBOT

- urcold.php - Script para remover arquivos de conteúdo restrito das categorias de eliminação inseridas erroneamente.
- cleanupusercategories.php - Remove categorias de artigos em páginas de usuário.
- fnc.php - Gera lista de fontes não confiáveis a partir da categoria da central de confiabilidade.
- editnoticesbot.php - Cria e elimina Editnotices de sobre variantes da Língua Portuguesa nos artigos.
- working.php - Textos em processo de transcrição no Wikisource que foram modificados recentemente.

## Redes sociais

- ead.php - Atualizador das redes sociais da Wikipédia em português com atualições da "Escolha do Artigo em Destaque".
- rss.php - Gera RSS utilizado pelo Zapier com atualizações da "SabiaQue" e "EventosAtuais"
- rsspotd.php - Gera RSS utilizado pelo Zapier com atualições da "Imagem do Dia".

## Utilitários

- db.php - Gerador de pedidos de abertura de discussões de bloqueio.
- siw.php - Script para auxiliar o envio de mensagens para o https://pt.wikipedia.org/wiki/WP:ESR-SIW
- voto.php - Verifica se usuário possui direito a voto de acordo com as regras vigentes da Wikipédia lusófona.
- sbl.php - Visualiza os domínios bloqueados pela lista de spam, fornecendo mais informações sobre sua inclusão.
- wikiportugal - Gera código para atualizar https://pt.wikipedia.org/wiki/Usuário:Vanthorn/Wikipedistas_de_Portugal

## Little disclaimer

Sou progamador amador, portanto os scripts foram escritos em PHP em estilo procedural e violando diversas regras de boas práticas de programação. Don't judge me.
