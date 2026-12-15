# Changelog — Comic

> Shipped website changes, one entry per PR. New features are tracked in
> [TODO.md](TODO.md) and [TODO-database.md](TODO-database.md) until they merge —
> once merged, they move here. Full history (pre-changelog) lives in `git log`.

Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) categories
(`Added`, `Changed`, `Fixed`, `Removed`) + the PR link at the end of each line.

## How to add an entry (PR authors)

1. Under `## [Unreleased]` below, add one bullet per user-visible change.
2. Pick the right category. Internal refactors with no visible effect go under
   `Changed` only if they matter to deploys; otherwise skip them.
3. End the line with the PR link: `([#NNN](https://github.com/cosmosgc/comic/pull/NNN))`.
4. On release, rename `## [Unreleased]` to `## [YYYY-MM-DD]` (or a version tag)
   and start a fresh empty `## [Unreleased]` on top.

Example:

```markdown
## [Unreleased]

### Fixed
- Comic upload no longer fails with nginx 413 on large comics ([#NNN](https://github.com/cosmosgc/comic/pull/NNN))
```

## [Unreleased]

### Changed
- Novas gorjetas, novos bounties, aportes, envios e recargas Cash ficam pausados por padrão; o histórico e a conciliação continuam acessíveis.
- A Stripe fica desativada por padrão para novas assinaturas, apoios, presentes, gorjetas e operações da carteira. O portal e a conciliação de operações anteriores continuam disponíveis com as credenciais configuradas.
- As recargas da carteira têm comissão de 10% para o site, e o nome da moeda pode ser definido no ambiente.
- A meta mensal de apoio inclui assinaturas e presentes Premium, além de gorjetas a criadores e apoios avulsos.
- O cabeçalho do leitor foi redesenhado para destacar capa, título e publicador, com gorjetas e ações de leitura mais fáceis de encontrar.
- Apoiadores premium ganham selo dourado e destaque visual no perfil, nos posts, no fórum e nos cards de comics, com opção de ocultar o destaque no perfil.

### Fixed
- O webhook da Stripe confirma a entrega de eventos de conclusão do checkout de assinatura sem tratá-los como pagamentos avulsos.
- O Premium reaproveita o checkout da assinatura para evitar cobranças duplicadas. Faturas que chegam antes do vínculo da assinatura podem ser reenviadas automaticamente pela Stripe.
- Descrições de comics bloqueados para visitantes mostram links como texto simples nos layouts de grade e lista da home
- **Importação — títulos longos na fila**: galerias com títulos acima de 255 caracteres (nome japonês + tradução) não falham mais ao criar o comic; o título e o autor são cortados no limite da coluna e o slug reserva espaço para o sufixo de duplicatas
- **Importação — o site não congela mais entre imagens**: as pausas anti-bloqueio saíram de dentro da requisição PHP e passaram a ser feitas pelo navegador entre os lotes; com um único worker PHP (nginx + um `php-cgi`), o site volta a responder durante a importação

### Added
- O painel de monetização lista repasses pendentes e permite reservar e registrar um Pix manual sobre saldo ganho na carteira de produção.
- A PushinPay também aceita Pix para Premium anual pré-pago, presentes e apoios avulsos.
- O acesso Premium de 30 dias pode ser pago em reais por Pix pela PushinPay, sem renovação automática.
- A integração Stripe Cash tem configuração separada para produção e pode recuperar recargas liquidadas pela consulta na carteira.
- A carteira pode operar com várias contas de pagamento, mantendo reservas, saques e reversões vinculados à conta de origem.
- A carteira Cash pode validar recargas, reversões e repasses a tradutores no sandbox da Stripe, sem movimentar dinheiro real.
- O painel de monetização estima o capital de giro necessário para cobrir despesas operacionais, reservas e compromissos da carteira em produção.
- Em hosts sem cron, bounties Cash vencidos devolvem as reservas quando o pedido ou uma carteira participante é acessada. A administração pode conciliar saques pendentes manualmente.
- A administração pode acompanhar saldos e operações da carteira por conta do provedor, sem misturar recargas, reversões e saques.
- A carteira registra reversões de recargas confirmadas pelo provedor e bloqueia novos aportes e saques enquanto houver saldo a regularizar.
- O admin local ganhou um editor para comparar e atualizar variáveis permitidas no `.env` remoto pelo FTPS do Deploy.
- Carteira Cash para bounties, com extrato, reserva de aportes, devolução automática por vencimento e saque do saldo ganho. As operações em reais dependem de um provedor de pagamento compatível.
- Usuários podem abrir bounties de tradução, reservar pontos e enviar comics para revisão privada antes da publicação.
- A navegação desktop exibe uma barra de meta mensal de doações ao site, configurável no admin.
- O admin ganhou um painel mensal de monetização com assinaturas, apoios avulsos, presentes e comissões de gorjetas.
- Leitores podem escolher um valor de gorjeta em reais e revisar a comissão e a tarifa estimada antes de pagar.
- Visitantes podem enviar gorjetas sem cadastro. Meu painel ganhou a guia Monetização, e a administração ganhou um relatório geral por mês e ambiente.
- A página de leitura do comic permite enviar uma gorjeta a quem publicou, quando o recebimento está ativo.
- Registro fiscal interno de gorjetas com histórico de configuração, declarações do operador e exportação CSV de pagamentos e reversões por ambiente e mês.
- Admin → Gorjetas centraliza oferta, ambiente, valores, comissão e tarifa estimada, com diagnóstico dos webhooks e dos repasses recebidos.
- Gorjetas opcionais para criadores brasileiros pelo Stripe Connect, com cadastro em Meu painel, comissão e tarifa estimada antes do checkout e devolução proporcional da comissão em estornos confirmados ou contestações perdidas. O recurso vem desativado.
- Meu painel reúne os comics e suas visualizações, seguidores, configurações do perfil, gerenciamento do Premium e presentes.
- Presentes premium de 1, 3 ou 12 meses com pagamento único, código válido por um ano, resgate autenticado e revogação em caso de estorno; sem renovação para quem recebe.
- Prévia de temas premium, molduras de avatar, cores de destaque e capa de coleção escolhida entre os comics da própria coleção; capa padrão continua gratuita.
- Admin → Premium mostra valores agregados de apoios avulsos, presentes e faturas de assinatura confirmadas, com conciliação histórica paginada e exclusão de estornos/contestações; não identifica pagadores, compara com o custo mensal informado e permite ocultar o selo no perfil.
- Apoio avulso sem assinatura pela Stripe, com três valores configuráveis em Admin → Premium e sem conceder benefícios premium; desligado por padrão.
- Admin → Usuários → Editar permite escolher o papel Usuário ou Admin, com proteção contra a remoção do próprio acesso administrativo.
- Apoio premium opcional com assinatura mensal ou anual pela Stripe, gerenciamento e cancelamento pelo portal Stripe, temas de perfil, pré-estreia de comics por 1 mês (membros mantêm 7 dias grátis) e configurações em Admin → Premium para oferta, valores em moeda e barreira de novos banners de tópicos; leitura e recursos essenciais seguem gratuitos.
- **Agenda administrativa de lançamentos**: nova visão mensal e semanal em Admin → Comics → Agenda para reagendar comics arrastando entre datas; os controles de navegação também aceitam comics soltos para mover entre meses e semanas, com animação e aviso de sucesso ou falha
- **Lista de comics do admin: colunas Páginas e Tamanho (MB)** — quantidade de páginas e tamanho em disco (capa + páginas) em colunas separadas, ambas ordenáveis clicando no cabeçalho; o tamanho (em bytes no atributo de ordem, com tooltip mostrando o valor exato) fica em cache por 6h e é recalculado quando páginas são criadas ou apagadas
- **Comics — envio em lote para o remoto**: a lista ganhou o filtro “Fora do remoto” (comics sem envio concluído para a outra instalação) e seleção múltipla com “Selecionar todos os listados”; “Enviar selecionados p/ remoto” manda um comic por vez com progresso por linha, pode ser parado e retomado, e o envio individual continua igual
- **Importação — busca e fila**: pesquise galerias no E-Hentai com paginação por cursor (aceita a URL de uma busca como `?f_search=…&next=…`), selecione várias e baixe em fila; cada comic entra com título, artista, tags e descrição da galeria no próximo dia livre, a fila pausa/retoma ao fechar a página e o formulário “Buscar galeria” por URL continua disponível
- **Importação — ordem e novas entradas na fila**: arraste as linhas pelo ⠿ para reordenar (a ordem salva é a que “Processar fila” segue), adicione uma galeria colando a URL da galeria ou de uma página dela, e inclua comics já no site pelo ID/título para baixar páginas pendentes/falhas ou, com “Baixar todas as páginas de novo”, apagar as atuais e baixar a galeria inteira outra vez
- **Importação — paginação, filtros e ordenação da fila**: a fila mostra 10 itens por página, com filtros **Todas**, **Na fila**, **Importando** e **Concluídas** (cada um com contagem) e ordenação por **Mais recentes** (padrão), **Mais antigas**, **Ordem da fila** ou **Título (A-Z)**; o ⠿ de arrastar aparece quando “Ordem da fila” está selecionada
- **Importação — limpeza de títulos**: imports individual e em fila removem trechos configurados do nome da galeria (ex.: `[Portuguese-BR]`), sem diferenciar maiúsculas, e normalizam espaços/separadores; a lista é editável em Admin → Importar → Configurações de importação (um por linha) e o padrão fica em `config/ehimport.php`
- **Admin de comics**: filtros para encontrar comics sem tags e possíveis duplicatas por título; denúncias não aparecem porque o sistema atual só registra denúncias de posts
- **Calendário de lançamentos**: nova página pública para acompanhar os próximos comics por data; títulos e capas de lançamentos distantes ficam ocultos para evitar spoilers
- **Importação — aviso de duplicatas**: ao buscar uma galeria, a pré-visualização procura o mesmo gid e títulos parecidos no banco; a galeria já importada é bloqueada e os títulos prováveis aparecem com percentual de semelhança e link para conferir antes de publicar
- **Login social e contatos**: entrar/cadastrar com Google, Discord, GitHub e X/Twitter (OAuth 2.0), conectar/desconectar provedores em **Editar perfil → Contas conectadas**, várias formas de contato salvas (WhatsApp, Telegram, Discord, e-mail e redes) com opção de ocultar do perfil público, e seleção de múltiplos contatos no passo **6 · Contato** do anúncio do Mercado
- **Mercado**: área de classificados separada do site, com comics à venda, itens físicos/digitais, serviços, fotos, tags, favoritos, chat de contato, denúncias e painel de anúncios — preço apenas de referência, sem pagamento ou intermediação. Moderação completa em **Admin → Mercado** (categorias, aprovação, destaques, denúncias e configurações)
- Comics **exclusivos para membros** (marca-se na edição do comic ou na lista do admin; visitante vê o card com cadeado e cai no login) e **pré-estreia de uma semana**: membros leem os agendados até 7 dias antes do lançamento
- Selos nos cards: **Novo** (últimos 7 dias), **Em breve** (agendado) e **Exclusivo**, mais a aba **Exclusivos** na home para membros; os admins veem todo o agendamento no calendário e no painel Admin
- Manutenção no painel (Admin → Migrações): botão **Limpar caches**, que roda `view:clear`, `config:clear`, `route:clear`, `cache:clear` e `event:clear` no servidor sem SSH — é o que destrava o erro 500 depois de um deploy que remove um pacote, quando as views compiladas do host continuam chamando as classes antigas (os manifests de pacotes/serviços são preservados)
- Gamificação: XP por interação (upload, post, resposta, comentário, curtida, coleção, busca, login) com aviso em tela, níveis por curva configurável, conquistas, sequência diária com bônus, notificações de nível/conquista, vitrine no perfil e página pública de **Ranking**
- Menu do site reorganizado: links agrupados em **Explorar** (Comics, Ranking, Novidades) e **Comunidade** (Comunidade, Fórum), botão **Publicar** sempre visível e um único ☰ no celular com grupos
- Entradas do changelog público (`changelogs/*.json`) para fórum, rede social (seguir/@usuário/salvos/hashtags), gamificação e o novo menu
- Atividades: novo registro "Iniciou leitura" — o primeiro acesso de um usuário logado a um comic aparece em Admin → Atividades (visitantes e comics agendados não geram registro; reaproveita o mesmo link "Ver" do comic)
- Admin de comics: data de lançamento editável direto na lista (campo `datetime-local`), badge "⏳ Em breve" enquanto o comic não foi publicado e atalho "Publicar agora" (`POST /admin/comics/{comic}/schedule`)
- **Fórum** (plano em `Docs/forum-plan.md`): área de discussão completa, separada do feed de comics e das rotas do site
- Fórum — estrutura: seções e quadros em dois níveis (criados pelo admin), tópicos do tipo discussão ou pergunta e respostas com citação, tudo renderizado em Markdown sanitizado (HTML bruto é escapado)
- Fórum — interação: reações idempotentes (👍😂😮😢), inscrição por tópico com aviso de novos posts, anexos de imagem, marcação de lidos/não lidos, busca (título, corpo, autor e tag), tags por tópico e respostas aceitas (solução) creditando XP a quem respondeu
- Fórum — UI afastada: layout próprio (`layouts.forum-layout`) com navbar violeta distinta e banner de "modo fórum"; a rota nomeada `forum.exit` (`GET /forum/exit`, declarada antes do catch-all `/{categorySlug}`) volta ao site normal a partir do banner, do navbar, do rodapé e do menu mobile; hover cards, toggle de seguir e toast de XP foram extraídos para `layouts.partials.interactions`, reutilizado pelos dois layouts
- Fórum — moderação: denúncias de tópicos e posts, fila de aprovação de posts, trancar/fixar/mover/aprovar, moderadores por quadro ou globais, banimentos temporários/permanentes (com aviso por notificação) e registro de auditoria em `forum_moderation_log`
- Fórum — admin (`/admin/forum`): painel com gráfico de atividade de 30 dias (Chart.js), CRUD da árvore de categorias com toggles de visível/trancado e painel de configurações (`forum_settings`) sobreposto ao `config/forum.php`; `ForumSeeder` cria a estrutura padrão (idempotente: `php artisan db:seed --class=ForumSeeder`)
- Fórum — gamificação e notificações: XP por tópico/resposta/reação/resposta aceita, conquistas `first_thread`, `conversationalist`, `helpful` e `moderator`, e `ForumNotification` entregue pelo sino/`notifications` já existente
- Novas migrations (prefixo `forum_`): `forum_categories`, `forum_threads`, `forum_posts`, `forum_post_reactions`, `forum_tags` + `forum_tag_thread`, `forum_attachments`, `forum_subscriptions`, `forum_thread_reads`, `forum_reports`, `forum_bans`, `forum_moderators`, `forum_moderation_log`, `forum_settings`
- Follows (§3): follow/unfollow button on profiles, hover cards and user lists; "Seguindo" feed tab; follower/following counts and paginated lists
- User handles (§4): unique `@handle` reserved on register, backfilled for existing accounts, used for profile URLs and reliable mentions
- Mentions + notifications (§5): `@handle` parsing notifies on mention, reply, quote, post like and new follower — delivered through the existing navbar bell and notifications feed
- Bookmarks (§6): per-post save button and a private "Salvos" page (own bookmarks only)
- Hashtags + trending (§7): `#tag` parsing on create/edit, a `/hashtag/{tag}` timeline, and an "Em alta" trending widget in the sidebar
- Moderation (§9): report a post from its action bar; new admin "Denúncias" review queue with review/dismiss actions
- New migrations: `follows`, `handle` on `users`, `bookmarks`, `hashtags` + `hashtag_post`, `reports`
- Admin Migrations panel: migration files vs. database comparison with one-click `migrate --force` (no console needed)
- Admin Deploy panel + `deploy:host` artisan command: incremental FTPS code sync with project verification gate, dry-run, cancel, vendor opt-in, and quick/full modes
- Upload page: live per-image sizes, totals, and remove-before-send list
- Sequential single-file comic uploads with in-browser image optimization (survives small nginx `client_max_body_size` caps)
- FTP Deploy skips user content (`public/storage/`) and never deletes remotely
- Posts: **excluir o próprio post** pelo menu de ações (autor ou admin, com confirmação) — as respostas/citações e as imagens do post somem junto; e **silenciar usuários** pelo perfil, escondendo os posts e as respostas da pessoa do feed, das hashtags e das listas de respostas, sem avisá-la
- Fórum — enquetes: tópico do tipo **Enquete** com pergunta, 2 a 10 opções, escolha única ou múltipla e data de encerramento opcional; voto com resultado em barras e troca de voto enquanto a enquete estiver aberta
- Fórum — **resumo semanal por e-mail** (opção no perfil, desligada por padrão) com os tópicos mais movimentados, e **reordenação por arrastar** de seções e quadros em Admin → Fórum → Categorias, com salvamento automático
- Fórum — **banner do tópico**: o autor envia uma imagem na criação ou depois pelo próprio tópico, exibida atrás do título com degradê horizontal (recurso público por enquanto; será premium)
- Fórum — **banner dos quadros**: configurado em Admin → Fórum → Categorias, aparece como herói grande na página do quadro e como miniatura na lista do fórum
- Admin → Fórum → Tópicos: ações de **editar** (título, quadro, tipo, banner e status) e **excluir** (lixeira reversível, com restauração pelo filtro "Removidos")
- Fórum — **enquadramento dos banners**: controles de horizontal/vertical com prévia ao vivo nos formulários de tópico e de quadro (admin), salvos como `object-position` no cabeçalho, no herói e nas miniaturas
- Importar galeria: ao concluir o download, a tela de progresso mostra **Enviar p/ remoto** (mesma transferência de Admin → Comics), oculto enquanto houver páginas falhadas
- Novas migrations: `edited_at` em `posts`, `mutes`, `forum_polls` + `forum_poll_options` + `forum_poll_votes` e `forum_digest` em `users`

### Changed
- **Fuso horário do painel administrativo**: atividades, relatório de horários de pico e análises mostram os horários em `America/Sao_Paulo`; configure `APP_DISPLAY_TIMEZONE` no `.env` para escolher outro fuso sem alterar o fuso usado pelo restante da aplicação
- **Comics — filtros e exclusão na lista**: os filtros de atenção (agora também **Em breve**, para lançamentos com data futura) viraram botões que ligam/desligam na hora e podem ser combinados (todos precisam bater), o estado fica na URL, e excluir um comic remove a linha sem recarregar — mantendo a página da tabela, a busca e os filtros (o formulário sem JS e os atalhos de exclusivo/agendar também preservam os filtros)
- **Mercado — visual**: superfícies sólidas, bordas finas, cantos menores, tipografia mais contida e âmbar só como acento; saíram gradientes, translucidez e pills, mantendo o layout e os fluxos de anúncio, filtros, favoritos, mensagens e moderação
- **Home — lançamentos sem afogar a primeira página**: a lista mostra todos os comics em **Pré-estreia** e no máximo **3 cards “Em breve”**, então uma fila longa de agendados não empurra mais os comics disponíveis para as páginas seguintes; para visitantes, os três próximos lançamentos seguem como cards bloqueados e o resto da primeira página fica com comics liberados
- Listas do site (home, busca e painel dos mais vistos) passam a ordenar pela **data de lançamento**, não pela data de upload — um comic agendado semanas antes aparece no topo no dia em que é liberado
- Navbar e painéis laterais reorganizados: menu completo só a partir de 1024px (abaixo disso vira o botão de hambúrguer, que antes aparecia só até 768px), busca adaptável e painéis laterais **encostados nas bordas da tela** — o layout virou full-width (o limite de 1280px deixava ~120px de margem em cada lado em telas largas), com os painéis fixos ao rolar e rolagem própria
- Descrição de comic importado: em vez do carimbo de origem, fica só o **link da galeria com o nome de quem publicou**; qualquer URL solta numa descrição agora também vira link clicável
- Lista de comics do admin: miniatura da capa ao lado do nome, com marcador “Sem capa” quando o comic ainda não tem imagem

### Fixed
- Envio ao remoto: comics com um número de página faltando (página apagada ou download que falhou) travavam o envio para sempre no mesmo número (ex.: parado em “62/204”); agora o envio pula o número que não existe e segue até finalizar no servidor remoto
- Fórum — anexos: as imagens de tópicos e respostas eram gravadas em `storage/app/public` e a URL dava 404 no host (sem symlink); agora usam `public/storage`, e a migration move os arquivos antigos
- Rolagem horizontal da página em telas médias: a navbar completa não cabia abaixo de ~1024px e os painéis de largura fixa ficavam presos dentro das colunas de 2/12 da grade
- Zoom da página no leitor: agora amplia até a largura da coluna (antes continuava limitado a 820px pelo `max-width` do container e estourava 100vw em telas pequenas)
- CSS morto/duplicado: `nav-link`, `admin-alert-info` e `admin-toggle-count` sem uso, componente `side-panel` nunca renderizado, estilos duplicados no leitor (`background-color` repetido, `100vw` na tela de login) e `px-4 py-6` repetido nas views que já recebem o container do layout
- `config/database.php` no longer fatals with `Class "Pdo\Mysql" not found` on PHP < 8.4 (SSL CA key resolved per version)
- `PageController@store` redirected to non-existent `comics.show` route (now `comics.showById`) — single-page adds 500'd after saving
- Migration table listing scoped to the project database (previously listed every DB on shared MySQL servers) and tolerant of Laravel 11 vs 12 schema shapes
- PHP upload limits raised via `public/.user.ini`; per-file/total caps enforced in validation and pre-checked in the browser
- Selo "editado" nos posts só aparece quando o texto muda de verdade — o contador de visualizações (`increment`) também atualizava `updated_at` e marcava posts como editados sem ninguém ter editado
- Acessibilidade: foco visível no teclado em links/botões/campos (site e admin), textos alternativos descritivos nas imagens de posts e avatares citados, e `type="button"`/`type="submit"` explícito nos botões
- Avatar padrão e imagem de compartilhamento agora vêm de `resources/images` pelo Vite (não somem em instalações novas); nomes de arquivo no upload são escapados antes de entrar na lista
