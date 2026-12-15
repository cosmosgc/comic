# Bounties de tradução — planejamento

> **Status:** pontos reservados e carteira **Cash** implementados. Recarga, extrato, reservas, devoluções e saques foram testados com um provedor simulado. Operações em dinheiro real dependem de integrar um provedor compatível.

## Objetivo

Permitir que usuários peçam a tradução de um comic e que outras pessoas aumentem a recompensa do pedido. Quem fizer a tradução envia o comic vinculado ao bounty. A publicação fica em revisão até a aprovação da equipe. A recompensa vai para a conta que enviou a submissão aprovada, independentemente do nome informado no campo de autoria.

## Fluxo

1. **Abrir o pedido.** Um usuário autenticado escolhe a fonte do original e cola o link. O formulário tenta preencher o título e mostrar uma miniatura do comic; links do E-Hentai também sugerem tags. O usuário revisa as sugestões, informa os idiomas de origem e destino, o escopo e o prazo. A página do bounty mostra a referência, a miniatura aprovada, as condições e o progresso da recompensa.
2. **Adicionar recompensa.** Usuários autenticados contribuem sem editar as condições do pedido; no modelo Cash, o próprio autor também pode contribuir. O total mostra de forma explícita se os valores estão reservados, prometidos ou confirmados. Após a primeira contribuição válida, a obra solicitada, o escopo, o idioma de destino e o prazo ficam bloqueados para edição comum. O autor ainda pode corrigir o título e as tags ou trocar a miniatura, desde que a edição não mude a obra solicitada. Correções de referência após uma contribuição passam pela moderação.
3. **Enviar a tradução.** O tradutor usa o formulário de publicação e escolhe o bounty. O comic fica **Em revisão**. Somente a conta que o enviou e a equipe de revisão podem acessar a prévia. O comic não aparece no feed, na busca, nas coleções públicas, no perfil, no calendário nem em links públicos, inclusive nas rotas por ID e slug. Arquivos de prévia também precisam desse controle de acesso.
4. **Revisar.** O admin compara a tradução com o escopo, confere idioma, ordem, completude e legibilidade das páginas, e verifica se a publicação atende às regras do site e às permissões aplicáveis. Pode pedir correções, rejeitar ou aprovar, com motivo registrado. Um admin não pode aprovar a própria submissão.
5. **Concluir.** Apenas uma submissão pode vencer. Na aprovação, o comic é publicado e inicia-se a entrega da recompensa à conta vencedora. **Tradução aprovada** e **Recompensa entregue** são estados distintos. Se o envio da recompensa falhar, a equipe pode tentar novamente sem duplicar a entrega nem trocar o vencedor.
6. **Expirar ou cancelar.** O prazo limita o envio de novas traduções. Em bounties de pontos, submissões recebidas no prazo continuam elegíveis para revisão. Quando um bounty Cash vence sem aprovação, as reservas voltam automaticamente às contas de quem contribuiu, mesmo se ainda houver revisão. O cancelamento tem motivo e histórico.

## Fontes e preenchimento automático

- **E-Hentai:** ao colar um link de galeria ou de uma página dela, reaproveitar o `EhTagLookupService` para identificar a galeria e consultar os metadados. Mostrar o título, a miniatura quando disponível e as tags sugeridas no próprio formulário. O usuário pode corrigir o título, remover sugestões ou adicionar tags antes de enviar. Reaproveitar a normalização e as categorias de tags já existentes no site.
- **Outros sites:** oferecer a opção **Outro site** com um campo para a URL pública do original e a ação **Buscar prévia**. Quando a página disponibilizar metadados públicos, sugerir o título e a miniatura anunciados pela própria página, priorizando Open Graph (`og:title`, `og:image`). Nessa opção, as tags são preenchidas manualmente.
- **Confirmação e edição da miniatura:** mostrar a prévia ao lado do título e do link original. Se a imagem sugerida não representar bem o comic, o autor pode removê-la ou enviar uma imagem própria, tanto na criação quanto na tela **Editar bounty** enquanto o pedido estiver aberto. Mostrar a nova prévia antes de salvar e aplicar às imagens enviadas os limites de formato e tamanho e as regras de conteúdo do site. A miniatura confirmada aparece no detalhe do bounty para ajudar quem for traduzir a reconhecer a obra. Se o link original mudar, a miniatura precisa ser confirmada novamente.
- **Consulta indisponível:** se a página não fornecer uma miniatura, exigir login ou não responder, manter o link e os campos já preenchidos. O usuário pode concluir o pedido sem imagem, e o detalhe usa um marcador visual no lugar dela.
- **Proteções da consulta:** usar cache por fonte e limitar a frequência, o tamanho e o tempo das buscas. Buscar apenas páginas e imagens públicas por HTTP(S), validando também redirecionamentos e destinos de imagens. A prévia é gerada a partir da imagem validada, sem carregar a página externa no navegador e sem expor URLs privadas ou que dependam de credenciais.
- **Somente referência, metadados e miniatura:** a abertura do bounty não baixa as páginas do original, não cria um comic e não dispara a fila de importação. A tradução é enviada separadamente e passa pela revisão normal do bounty.

## Modelo da recompensa

Na primeira versão, cada ponto de experiência acumulado dá direito a um ponto de contribuição. Reservas, devoluções e recompensas alteram somente o saldo de bounties, sem reduzir a experiência nem alterar o nível do perfil. Os pontos não têm conversão em dinheiro. A publicação do comic e a entrega dos pontos são confirmadas na mesma transação.

| Modelo | O que aparece no bounty | O que acontece após a aprovação |
| --- | --- | --- |
| **Pontos do site** | Saldo reservado das contribuições. | Os pontos são transferidos ao vencedor. Sem vencedor, voltam aos apoiadores. É o caminho mais simples para entregar uma recompensa garantida sem movimentar dinheiro. |
| **Promessas em reais** | Valor prometido, identificado como não garantido. | Contribuintes recebem um link para pagar ao vencedor, se a conta dele estiver habilitada. A página separa promessa de pagamento confirmado. |
| **Carteira Cash (modelo escolhido)** | Cash já creditado e reservado para o bounty. | O Cash reservado vira saldo ganho do tradutor. Sem vencedor, cada aporte volta ao saldo comprado do apoiador. |

As gorjetas atuais cobram diretamente para um destinatário já conhecido. O fluxo existente pode servir de base para a cobrança **após** a escolha do vencedor, mas não garante uma recompensa antes da aprovação.

### Carteira Cash: recarga, reservas e saques

O **estorno da recarga** reverte total ou parcialmente uma cobrança e devolve reais ao pagador pelo meio original. A **devolução de um aporte** solta Cash reservado e devolve esse saldo à carteira de quem contribuiu. O **saque** é um pagamento separado ao titular do saldo ganho pela tradução; ele não reverte a recarga nem devolve dinheiro ao apoiador.

1. **Recarga a partir de R$ 5,00.** O mínimo se aplica ao valor pago em reais, antes das taxas. R$ 5,00 pagos não viram automaticamente 5 Cash. O checkout mostra quanto será cobrado, as taxas aplicáveis e quanto Cash será creditado. O saldo só é creditado após confirmação do provedor.
2. **Conversão e taxas.** O site recebe **10% do valor bruto da recarga**, sem taxa fixa nessa etapa. A tarifa do provedor é descontada à parte. Em **Admin → Bounties → Taxas da carteira**, a administração define a cotação inicial, as tarifas do provedor e a comissão de saque, que é independente. A primeira cotação fica fixa para preservar o valor dos saldos existentes; alterações de taxas valem para novas cotações. As condições e o arredondamento ficam registrados por operação. Exemplo: com R$ 5,00 pagos, R$ 0,50 de comissão do site, R$ 0,30 de tarifa do provedor e cotação de R$ 1,00 por Cash, o usuário recebe **4,20 Cash**. O nome exibido da moeda vem de `CASH_CURRENCY_NAME` no `.env` (padrão: `Cash`).
3. **Saldos distintos.** **Cash comprado** financia pedidos e não pode ser sacado. **Cash reservado** fica vinculado a um aporte no bounty e não pode ser gasto novamente. **Cash ganho** vem de uma tradução aprovada e pode ser sacado por quem a enviou, após verificação do recebedor.
4. **Aportes e prazo.** O autor e os demais usuários podem reservar Cash comprado várias vezes no mesmo pedido. Cada aporte tem seu próprio registro. Se o prazo vencer sem aprovação, mesmo com uma tradução em revisão, a expiração devolve automaticamente o valor integral de cada aporte ao saldo comprado da conta que o fez. A devolução fica visível no extrato e não exige solicitação do usuário nem cobra nova taxa. Um estorno da recarga ao meio original é uma operação distinta.
5. **Saque e comissão.** Antes de confirmar o saque, mostrar o Cash debitado, o equivalente bruto em reais, a tarifa do provedor, a comissão do site e o valor líquido a receber. Aplicar cada taxa somente na etapa em que foi informada. Reservar o saldo ganho enquanto o saque estiver pendente, efetivar o débito após confirmação e liberar a reserva se o saque falhar definitivamente.
6. **Registro e consistência.** Manter um extrato por usuário com recargas, taxas, reservas, devoluções, recompensas e saques. Registrar valores em centavos de BRL e unidades mínimas de Cash, sem ponto flutuante. Tratar reenvios e confirmações duplicadas sem criar saldo, cobrar taxas ou pagar duas vezes. Uma aprovação depois do prazo não pode consumir Cash já elegível para liberação.
7. **Recarga revertida.** O provedor informa o valor cumulativo de estornos confirmados e contestações definitivamente perdidas. A carteira desconta a parte proporcional do Cash originalmente creditado, começando pelo saldo comprado. Se uma parte já estiver comprometida ou tiver sido usada, ela é registrada como pendência da conta que recarregou. Aportes, saques novos e a aprovação de bounties financiados por uma conta com pendência ficam bloqueados até a regularização. Novas recargas e reservas devolvidas abatem a pendência primeiro; saldo ganho e saques já processados de outras contas não são estornados automaticamente. Eventos duplicados ou fora de ordem não repetem o débito.

**Provedores da carteira.** A carteira aceita vários adaptadores no mesmo ambiente. As integrações existentes de Premium, apoios e gorjetas permanecem como estão. O adaptador Stripe separa teste e produção; o da Segpay ainda depende da documentação da conta sobre checkout, validação de cobrança e estorno e pagamento a tradutores. Antes de movimentar dinheiro real, o provedor precisa aceitar a atividade do site e o fluxo completo. Os pontos antigos não se convertem em Cash.

- `CASH_DEFAULT_GATEWAY` define a conta sugerida para novas operações. Quando há várias contas com tarifas configuradas, a carteira permite escolher a conta na recarga ou no saque, e o autor escolhe a conta da recompensa ao criar o bounty Cash. A reserva, a devolução e a recompensa usam a conta desse bounty.
- Saldos, cotações, estornos e saques permanecem vinculados à conta de origem. Trocar o padrão não migra saldos nem interrompe operações nas contas que continuam configuradas. O admin pode conciliar saques da conta que está consultando.
- Os adaptadores adicionais são registrados com a etiqueta `CashWallet::GATEWAY_TAG` e recebem webhooks em `/cash/webhook/{identificador-da-conta}`. O endereço anterior da Stripe continua funcionando. `CASH_PROVIDER_FEES` contém um objeto JSON indexado pelo identificador da conta adicional, com `provider_topup_bps`, `provider_topup_fixed`, `provider_withdrawal_bps` e `provider_withdrawal_fixed`. As tarifas fixas são em centavos. A cotação e as comissões do site continuam comuns; as tarifas da conta Stripe original continuam no admin.

A documentação pública da Segpay separa o [checkout e os postbacks](https://gethelp.segpay.com/docs/Content/DeveloperDocs/ProcessingAPI/Home-ProcessingAPI.htm) dos [pagamentos a parceiros no Merchant Portal](https://gethelp.segpay.com/docs/Content/MPDocs/MyPartners/AddNewPartnerPayments.htm). Para automatizar saques, é preciso confirmar com a Segpay qual API da conta permite identificar o recebedor, enviar um pagamento uma única vez e consultar o resultado.

#### Stripe: sandbox e produção

- **Sandbox:** em ambiente fora de produção, definir `CASH_STRIPE_TEST_ACCOUNT`, `CASH_STRIPE_TEST_SECRET` e `CASH_STRIPE_TEST_WEBHOOK_SECRET`.
- **Produção:** após a confirmação da Stripe, definir `CASH_STRIPE_LIVE_ACCOUNT`, `CASH_STRIPE_LIVE_SECRET` e `CASH_STRIPE_LIVE_WEBHOOK_SECRET` diretamente no servidor com `APP_ENV=production`. Configurar a cotação e as tarifas em **Admin → Bounties → Taxas da carteira** e então definir `CASH_STRIPE_LIVE_ENABLED=true`. Se houver cache de configuração, recarregá-lo. A integração fica desligada por padrão e valida se a chave corresponde à conta configurada.
- No ambiente correspondente da Stripe, criar um destino de webhook separado para a carteira e enviar os eventos da conta da plataforma `payment_intent.succeeded`, `charge.updated`, `charge.refunded`, `refund.created`, `refund.updated` e `charge.dispute.closed` para `/cash/webhook`. O site valida a assinatura e consulta a Stripe antes de creditar ou reverter Cash. Se a cobrança ainda não estiver disponível no saldo Stripe, o webhook responde `503`. Sem cron, **Consultar recarga** na carteira recupera a confirmação após a liquidação mesmo se a Stripe já tiver parado de reenviar o webhook.
- O saque transfere o valor líquido do saldo da plataforma para a conta Connect brasileira verificada do tradutor, cadastrada no mesmo ambiente e vinculada à plataforma. A confirmação indica que a conta Connect recebeu o repasse; o depósito bancário segue o calendário da Stripe. Se faltar saldo na plataforma, a operação fica pendente. Uma operação antiga sem transferência localizada exige conferência manual antes de qualquer novo envio.

### Capital de giro

Em **Admin → Monetização → Capital de giro**, a administração informa em reais o saldo disponível no banco e no provedor, as despesas operacionais a cobrir e uma reserva extra para estornos e imprevistos. Os valores são atualizados manualmente, com data da última atualização, e independem do mês e do ambiente selecionados no relatório de gorjetas.

- **Caixa disponível** = saldo disponível no banco + saldo disponível no provedor. Não contar valores aguardando liquidação nem somar o mesmo dinheiro nos dois lados de uma transferência.
- **Meta de caixa** = despesas operacionais + reserva extra + compromissos brutos da carteira das contas ativas em produção. Os compromissos incluem Cash comprado, reservado em bounties, ganho disponível e reservado para saques, convertidos pela cotação da carteira. Os saques pendentes já fazem parte do total.
- **Diferença** = caixa disponível − meta. O painel mostra quanto falta ou quanto sobra. Sem provedor ativo em produção ou sem cotação, mostra uma **meta parcial**, que inclui apenas despesas e reserva extra e não confirma a cobertura dos saldos dos usuários.

O capital próprio pode adiantar saques enquanto uma recarga aguarda liquidação. Um estorno após o pagamento ao tradutor pode gerar perda; a comissão do site ajuda a absorvê-la, mas não garante a cobertura. O painel estima a necessidade de caixa e não consulta saldos bancários nem executa pagamentos.

### Aportes diretos em reais — protótipo anterior

Este fluxo foi testado com um provedor simulado. O modelo Cash acima substitui os aportes diretos como direção do produto; as regras a seguir ficam como referência do protótipo.

1. **Financiar antes da aprovação.** Qualquer usuário autenticado, inclusive quem criou o bounty, pode adicionar recompensa em BRL quantas vezes quiser enquanto o pedido estiver aberto. Cada aporte é registrado separadamente, com seu próprio valor, confirmação e eventual devolução. O total da recompensa só aumenta depois que o provedor confirma o pagamento e a disponibilidade dos fundos para repasse ou devolução.
2. **Aprovar antes do vencimento.** O prazo exibido é o limite para escolher um vencedor e liberar a recompensa. Uma tradução em revisão não suspende esse prazo. A equipe deve conhecer o prazo antes de aceitar a revisão; se o vencer, nenhuma aprovação posterior pode consumir o dinheiro já elegível para devolução.
3. **Liberar ao vencedor.** Uma aprovação válida reserva a liberação para a conta verificada de quem enviou a tradução vencedora. A interface distingue **Tradução aprovada**, **Repasse pendente** e **Recompensa paga**. Se houver falha, a equipe pode repetir a operação sem pagar duas vezes.
4. **Devolver ao vencer.** Se o pedido chegar ao prazo sem aprovação, cada apoiador pode usar **Solicitar devolução** em **Minhas contribuições**. O valor da contribuição volta ao meio de pagamento original. A interface mostra **Disponível para devolução**, **Devolução em andamento** ou **Devolvido**, com atualização pela confirmação do provedor. Cancelamentos antes da aprovação também liberam a devolução.
5. **Impedir corrida entre aprovação e devolução.** Registrar a aprovação ou o encerramento com exclusão mútua. Uma confirmação de pagamento que só chegue depois do encerramento não aumenta a recompensa: a contribuição fica elegível para devolução. Repetir solicitações ou receber eventos duplicados não causa estornos ou repasses duplicados.

**Dependência para operar em produção:** confirmar um provedor que aceite a atividade do site e suporte cobranças em BRL, fundos disponíveis pelo prazo do pedido, repasse posterior a um tradutor verificado e estorno ao meio original. A integração de gorjetas existente não fornece esse fluxo. O adaptador de pagamento deve validar webhooks e confirmar a disponibilidade dos fundos, isolamento de contas e ambientes e idempotência. Sem adaptador, a opção em reais fica indisponível. Os bounties atuais em pontos mantêm suas regras e não são convertidos em dinheiro.

## Telas e registros

- **Área de bounties:** listagem com filtros por idioma e estado, formulário de criação e edição e detalhes com condições, prazo, recompensa e ação de contribuir.
- **Meu painel:** pedidos criados, contribuições, traduções enviadas e situação da recompensa.
- **Admin → Bounties:** fila de revisão, prévia privada, decisão com justificativa e acompanhamento de entregas e devoluções. **Operações da carteira** mostra saldos, saques pendentes e pendências de recarga por conta do provedor, com filtros de tipo e situação.
- **Registro de operações:** guardar pedido, contribuição, submissão, decisão e movimentação da recompensa com data, responsável e estado. Separar o estado do bounty, o estado da submissão e o estado da recompensa.

## Implementação proposta

1. **Pedidos e navegação:** criar os registros de bounty e as páginas de criação, consulta e acompanhamento. Integrar as sugestões do E-Hentai e a busca de prévia de outras fontes, com preenchimento manual quando necessário.
2. **Submissão e revisão:** integrar com a publicação de comics, proteger as prévias e implementar as decisões administrativas e notificações.
3. **Recompensas:** implementar o modelo escolhido, incluindo expiração, devoluções e prevenção de entregas duplicadas. Se houver dinheiro, separar sandbox e produção e confirmar pagamentos pelo provedor antes de creditá-los.

A expiração roda pelo comando agendado `bounties:expire`. Em instalações sem scheduler, a equipe pode executar a mesma operação em **Admin → Bounties → Encerrar pedidos vencidos elegíveis**.

O comando `cash:reconcile-withdrawals`, agendado a cada cinco minutos, consulta saques pendentes no provedor. Uma confirmação encerra o saque; uma falha definitiva libera a reserva. Respostas pendentes e falhas de comunicação mantêm o saldo reservado. A mesma operação pode ser consultada mais de uma vez sem repetir o pagamento.

Em **Admin → Bounties → Operações da carteira → Rotinas agendadas**, a equipe pode verificar quando as duas rotinas foram executadas pelo agendador e se a última execução falhou ou está atrasada. Para funcionar no host, o Laravel precisa receber `schedule:run` regularmente e compartilhar o cache entre o PHP do cron e o da aplicação.

**Host sem cron:** bounties Cash vencidos são encerrados na primeira visita ao pedido ou quando um dos apoiadores abre a carteira ou faz outro aporte. Os valores voltam ao saldo de todos os apoiadores do pedido uma única vez. Sem acesso ao site, não há execução no minuto do vencimento; a equipe pode adiantar o processamento em **Admin → Bounties → Encerrar pedidos vencidos elegíveis**. Em **Operações da carteira**, o admin pode usar **Conciliar saques pendentes agora** quando o provedor estiver ativo e houver saques pendentes. Essa conciliação não aparece como execução agendada.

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
- Uma recarga de R$ 5,00 mostra as taxas e o Cash líquido antes da cobrança. A confirmação duplicada não credita Cash duas vezes.
- O autor e os demais usuários podem fazer vários aportes em Cash. Se o prazo vencer sem aprovação, cada reserva volta integralmente e uma única vez ao saldo comprado da respectiva conta, mesmo que ainda haja tradução em revisão.
- Apenas o Cash ganho pode ser sacado. O tradutor vê tarifa, comissão e valor líquido antes da confirmação; um saque pendente impede o uso repetido do mesmo saldo.
