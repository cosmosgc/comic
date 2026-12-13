# Bounties de tradução — planejamento

> **Status:** proposta. O modelo da recompensa ainda precisa ser decidido.

## Objetivo

Permitir que usuários peçam a tradução de um comic e que outras pessoas aumentem a recompensa do pedido. Quem fizer a tradução envia o comic vinculado ao bounty. A publicação fica em revisão até a aprovação da equipe. A recompensa vai para a conta que enviou a submissão aprovada, independentemente do nome informado no campo de autoria.

## Fluxo

1. **Abrir o pedido.** Um usuário autenticado escolhe a fonte do original e cola o link. O formulário tenta preencher o título e mostrar uma miniatura do comic; links do E-Hentai também sugerem tags. O usuário revisa as sugestões, informa os idiomas de origem e destino, o escopo e o prazo. A página do bounty mostra a referência, a miniatura aprovada, as condições e o progresso da recompensa.
2. **Adicionar recompensa.** Outros usuários autenticados contribuem sem editar as condições do pedido. O total mostra de forma explícita se os valores estão reservados, prometidos ou confirmados. Após a primeira contribuição válida, a obra solicitada, o escopo, o idioma de destino e o prazo ficam bloqueados para edição comum. O autor ainda pode corrigir o título e as tags ou trocar a miniatura, desde que a edição não mude a obra solicitada. Correções de referência após uma contribuição passam pela moderação.
3. **Enviar a tradução.** O tradutor usa o formulário de publicação e escolhe o bounty. O comic fica **Em revisão**. Somente a conta que o enviou e a equipe de revisão podem acessar a prévia. O comic não aparece no feed, na busca, nas coleções públicas, no perfil, no calendário nem em links públicos, inclusive nas rotas por ID e slug. Arquivos de prévia também precisam desse controle de acesso.
4. **Revisar.** O admin compara a tradução com o escopo, confere idioma, ordem, completude e legibilidade das páginas, e verifica se a publicação atende às regras do site e às permissões aplicáveis. Pode pedir correções, rejeitar ou aprovar, com motivo registrado. Um admin não pode aprovar a própria submissão.
5. **Concluir.** Apenas uma submissão pode vencer. Na aprovação, o comic é publicado e inicia-se a entrega da recompensa à conta vencedora. **Tradução aprovada** e **Recompensa entregue** são estados distintos. Se o envio da recompensa falhar, a equipe pode tentar novamente sem duplicar a entrega nem trocar o vencedor.
6. **Expirar ou cancelar.** O prazo limita o envio de novas traduções; submissões recebidas no prazo continuam elegíveis para revisão. Se nenhuma for aprovada, o bounty encerra sem vencedor. Reservas são devolvidas e promessas são encerradas conforme o modelo escolhido. O cancelamento tem motivo e histórico.

## Fontes e preenchimento automático

- **E-Hentai:** ao colar um link de galeria ou de uma página dela, reaproveitar o `EhTagLookupService` para identificar a galeria e consultar os metadados. Mostrar o título, a miniatura quando disponível e as tags sugeridas no próprio formulário. O usuário pode corrigir o título, remover sugestões ou adicionar tags antes de enviar. Reaproveitar a normalização e as categorias de tags já existentes no site.
- **Outros sites:** oferecer a opção **Outro site** com um campo para a URL pública do original e a ação **Buscar prévia**. Quando a página disponibilizar metadados públicos, sugerir o título e a miniatura anunciados pela própria página, priorizando Open Graph (`og:title`, `og:image`). Nessa opção, as tags são preenchidas manualmente.
- **Confirmação e edição da miniatura:** mostrar a prévia ao lado do título e do link original. Se a imagem sugerida não representar bem o comic, o autor pode removê-la ou enviar uma imagem própria, tanto na criação quanto na tela **Editar bounty** enquanto o pedido estiver aberto. Mostrar a nova prévia antes de salvar e aplicar às imagens enviadas os limites de formato e tamanho e as regras de conteúdo do site. A miniatura confirmada aparece no detalhe do bounty para ajudar quem for traduzir a reconhecer a obra. Se o link original mudar, a miniatura precisa ser confirmada novamente.
- **Consulta indisponível:** se a página não fornecer uma miniatura, exigir login ou não responder, manter o link e os campos já preenchidos. O usuário pode concluir o pedido sem imagem, e o detalhe usa um marcador visual no lugar dela.
- **Proteções da consulta:** usar cache por fonte e limitar a frequência, o tamanho e o tempo das buscas. Buscar apenas páginas e imagens públicas por HTTP(S), validando também redirecionamentos e destinos de imagens. A prévia é gerada a partir da imagem validada, sem carregar a página externa no navegador e sem expor URLs privadas ou que dependam de credenciais.
- **Somente referência, metadados e miniatura:** a abertura do bounty não baixa as páginas do original, não cria um comic e não dispara a fila de importação. A tradução é enviada separadamente e passa pela revisão normal do bounty.

## Modelo da recompensa — decisão em aberto

| Modelo | O que aparece no bounty | O que acontece após a aprovação |
| --- | --- | --- |
| **Pontos do site** | Saldo reservado das contribuições. | Os pontos são transferidos ao vencedor. Sem vencedor, voltam aos apoiadores. É o caminho mais simples para entregar uma recompensa garantida sem movimentar dinheiro. |
| **Promessas em reais** | Valor prometido, identificado como não garantido. | Contribuintes recebem um link para pagar ao vencedor, se a conta dele estiver habilitada. A página separa promessa de pagamento confirmado. |
| **Reais com recompensa garantida** | Valores já cobrados e confirmados pelo provedor. | O provedor libera o valor ao vencedor ou devolve as contribuições se não houver vencedor. Antes de implementar, é preciso confirmar que um provedor aceita esse fluxo e a atividade do site. |

As gorjetas atuais cobram diretamente para um destinatário já conhecido. O fluxo existente pode servir de base para a cobrança **após** a escolha do vencedor, mas não garante uma recompensa antes da aprovação.

## Telas e registros

- **Área de bounties:** listagem com filtros por idioma e estado, formulário de criação e edição e detalhes com condições, prazo, recompensa e ação de contribuir.
- **Meu painel:** pedidos criados, contribuições, traduções enviadas e situação da recompensa.
- **Admin → Bounties:** fila de revisão, prévia privada, decisão com justificativa e acompanhamento de entregas e devoluções.
- **Registro de operações:** guardar pedido, contribuição, submissão, decisão e movimentação da recompensa com data, responsável e estado. Separar o estado do bounty, o estado da submissão e o estado da recompensa.

## Implementação proposta

1. **Pedidos e navegação:** criar os registros de bounty e as páginas de criação, consulta e acompanhamento. Integrar as sugestões do E-Hentai e a busca de prévia de outras fontes, com preenchimento manual quando necessário.
2. **Submissão e revisão:** integrar com a publicação de comics, proteger as prévias e implementar as decisões administrativas e notificações.
3. **Recompensas:** implementar o modelo escolhido, incluindo expiração, devoluções e prevenção de entregas duplicadas. Se houver dinheiro, separar sandbox e produção e confirmar pagamentos pelo provedor antes de creditá-los.

## Critérios de aceite

- Um link válido do E-Hentai sugere título e tags editáveis sem baixar páginas. Se a consulta falhar, o usuário ainda consegue salvar o pedido manualmente.
- Um link de outro site com metadados públicos sugere título e miniatura. A imagem só aparece no detalhe após confirmação; se a consulta falhar ou não retornar imagem, o usuário ainda consegue criar o pedido com título e tags manuais.
- O autor pode substituir a miniatura sugerida por uma imagem própria ou removê-la, mesmo após receber uma contribuição, enquanto o bounty estiver aberto. A edição preserva a obra solicitada, as contribuições e as condições bloqueadas.
- Vários usuários podem contribuir para o mesmo pedido, e o total muda apenas quando uma contribuição atinge o estado previsto pelo modelo.
- Um visitante ou outro usuário não consegue acessar o comic em revisão nem suas páginas por um link direto.
- Uma rejeição mantém o comic fora do catálogo e permite que a pessoa autorizada corrija e reenvie a tradução, se a revisão permitir.
- Duas aprovações concorrentes não elegem dois vencedores. Repetir uma aprovação ou receber novamente uma confirmação não duplica a entrega.
- Ao aprovar, o público consegue ler o comic e o bounty identifica quem venceu. A recompensa é creditada à conta que enviou a submissão aprovada.
- Um bounty encerrado sem vencedor devolve as reservas ou encerra as promessas conforme o modelo escolhido.
