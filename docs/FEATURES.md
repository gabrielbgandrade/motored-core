# Motored Core — Funcionalidades (para o dono da loja)

Plugin base da Motored Neumáticos. Tudo se configura em **WooCommerce > Ajustes > Motored** (os nomes das telas
aparecem em espanhol/es_AR). Nas páginas públicas só entram um script mínimo no checkout e outro na página do produto
(este só se o módulo de fotos estiver ligado).
Estado: código e testes automáticos prontos; **nada foi testado ainda numa loja real** (veja o fim do documento).

## Base
- **O que faz:** carrega cada módulo só onde precisa, guarda as opções de cada módulo em separado, cria as tabelas da
  Recuperação ao ativar, cancela as tarefas ao desativar e limpa os dados ao desinstalar (só se você marcar).
- **Onde:** Motored > Avanzado (última seção do menu, depois de Estado; só para administradores — `manage_options`: gerentes da loja não a veem, não abrem a URL direta e o POST é ignorado com aviso; apagar dados ao desinstalar: não por padrão; nível de log: warning) e Estado (diagnóstico).
- **Limite:** exige WooCommerce ativo; sem ele o plugin avisa e não faz nada.

## WhatsApp (Waha)
- **O que faz:** único canal de envio por WhatsApp (via o seu servidor WAHA). Todos os módulos enviam por aqui.
- **Onde:** Motored > WhatsApp. URL e chave do WAHA, sessão, código do país.
- **Chave (API key) do WAHA:** configurada pelo próprio painel, sem tocar no `wp-config.php` (ou, se preferir, pela constante
  `MOTORED_WAHA_API_KEY`, que tem prioridade e deixa o campo só de leitura). A chave é guardada cifrada e **nunca é mostrada de novo**:
  a tela só diz "Clave guardada", com "Reemplazar" (digite a nova; campo vazio mantém a atual) e "Borrar clave" (pede confirmação).
  Só administradores (`manage_options`) veem e mudam a URL e a chave; gerentes da loja não. Se você trocar o servidor da URL do WAHA,
  a chave guardada é apagada por segurança e precisa ser digitada de novo. URL com usuário/senha embutidos é recusada.
  Se o `wp-config.php` mudar as chaves de segurança (salts), a chave guardada fica ilegível: a tela avisa "Volvé a ingresar la clave".
  Em Estado aparece só "API key: configurada (panel/constante) / no configurada / ilegible". Salvar, trocar e apagar ficam no log (usuário, sem a chave).
- **Fluxo:** toda mensagem entra numa fila (Action Scheduler) e nunca é enviada durante a visita do cliente. Antes de enviar:
  pausa do disjuntor, limite por minuto/hora, espaçamento entre mensagens, teto diário e checagem da sessão.
  Tenta de novo até 3 vezes (após 1 e 5 minutos).
- **Padrões:** 6 por minuto, 100 por hora, 20–60 s entre mensagens, 150 por dia (as de baixa prioridade usam até 60 %),
  disjuntor após 5 falhas seguidas por 15 min, país 54, simula "digitando" (máx. 3 s).
- **Prioridades:** avisos de pedido = alta; recuperação e pedidos de avaliação = baixa.
- **Interruptor geral "Enviar mensajes" (desligado por padrão):** desligado, nenhuma mensagem sai; os jobs são descartados
  e o pedido/linha recebe a nota "envío desactivado".
- **Modo de prueba (ligado por padrão):** ao ligar o interruptor pela primeira vez, só recebem os números da lista permitida
  (um por linha); os demais são descartados com a nota "modo de prueba". Para escrever a clientes reais, desligue o modo de prueba.
  O estado (desligado / prueba / real) aparece em Estado e como aviso no topo da seção WhatsApp.
- **Limites:** só texto; não recebe respostas; o botão de teste vai direto ao WAHA (funciona com o interruptor desligado).

## Avisos de pedido (OrderNotifications)
- **O que faz:** WhatsApp ao cliente quando o pedido vai para *em espera*, *processando*, *concluído*, *reembolsado*, quando você
  adiciona uma *nota ao cliente*. Só há avisos ao cliente: o aviso ao administrador foi removido (opções antigas salvas são ignoradas).
- **Onde:** Motored > Mensajes. Ligar/desligar e editar o texto de cada evento. Variáveis: `{first_name}`, `{order_number}`,
  `{order_total}`, `{order_items}`, `{order_url}`, `{store_name}`, `{customer_note}`; variações `{Hola|Buenas}`.
- **Fluxo:** mudança de status → um job na fila por evento (uma vez por pedido e evento) → o texto é montado no envio (se o status
  mudou de novo, não envia) → nota privada no pedido ("WhatsApp sent / failed").
- **Padrões:** todos os eventos ligados; pedidos criados à mão não avisam.
- **Limites:** sem consentimento nem descadastro próprio (são avisos transacionais); uma nota ao cliente com o mesmo texto não se repete.

## Seguimento do envio (OrderTracking)
- **O que faz:** guarda um código de seguimento por pedido (transportadora, código e link manual opcional), mostra ao cliente e avisa por WhatsApp e e-mail. Não consulta nenhuma transportadora.
- **Onde:** Motored > Seguimiento (lista de transportadoras com modelo de URL `{code}`, interruptores, textos do WhatsApp) e a caixa "Seguimiento" na edição do pedido. A lista começa **vazia**: você cadastra as transportadoras e as URLs; "Otra / link manual" sempre existe. O id é gerado sozinho a partir do nome (somente leitura depois de salvo); o modelo de URL precisa ser https e conter `{code}` (exemplo: `https://rapiboy.com/seguimientoPedido?id={code}`), senão a linha não é salva e aparece um erro; cada linha mostra uma "Vista previa" com um código de exemplo.
- **Link:** o link manual (só https) tem prioridade; senão vale o modelo da transportadora com o código; sem nenhum, só aparece o código.
- **Cliente:** vê transportadora, código e botão na página do pedido e nos e-mails de processando e concluído; variáveis novas nos textos de WhatsApp: `{tracking_carrier}`, `{tracking_code}`, `{tracking_url}`, `{tracking_block}` (o texto padrão de concluído já traz o bloco quando há código).
- **Aviso ao salvar:** código novo ou alterado envia UM WhatsApp (prioridade alta) e UM e-mail dedicado, cada canal uma vez por código, com atraso configurável (padrão 3 min) para que um "concluído" enviado no mesmo clique leve o código primeiro; se a mensagem de concluído já levou o código, o aviso dedicado não sai. O resultado vira nota privada (sem telefone nem texto).
- **Pula com nota:** pedido criado à mão (salvo se OrderNotifications os inclui), sem telefone ou e-mail válido.
- **Limites:** sem consulta de status; um registro por pedido; o WhatsApp só sai com o envio ligado (veja Waha).

## Recuperação (carrinhos e pedidos sem pagar)
- **O que faz:** recupera carrinhos abandonados e pedidos pendentes, falhados ou em espera de pagamento.
- **Onde:** Motored > Recuperación (sequências, janela de horário, cupom) e WooCommerce > Carritos abandonados (lista, detalhe,
  envio manual, notas). E-mails: WooCommerce > Ajustes > Emails (lembrete de pagamento e de carrinho, "Motored").
- **Carrinho:** o checkout captura e-mail/telefone/nome (~1,5 s depois de digitar; vale para checkout clássico e de Blocos).
  Com 60 min sem atividade: passo 1 WhatsApp; com 24 h: passo 2 e-mail; o passo 3 vem desligado (72 h).
- **Pedidos:** pendente/falhado: WhatsApp aos 30 min, e-mail às 24 h; em espera: WhatsApp às 24 h, sem segundo passo.
  Se o pedido é pago antes de um passo, nada é enviado (fica *convertido*); se é pago depois de uma mensagem, fica *recuperado*.
  Cancelado: conforme o ajuste, restaura o carrinho ou encerra.
- **Regras de envio:** só entre 09:00 e 21:00 (fora da janela adia), máx. 1 mensagem por 24 h e 3 por semana por número,
  pula se não há estoque ou se já comprou, e-mail de reserva se o WhatsApp falhar (ligado).
- **Links:** o link de recuperação (7 dias) restaura o carrinho e abre o checkout. O link de descadastro mostra uma tela com botão;
  só ao confirmar (POST) suprime número/e-mail e para a sequência.
- **Padrões:** módulo **desligado** (ligue quando o WhatsApp estiver em modo real ou de teste); dados por 30 dias; cupom vazio.
- **Limites:** o link de recuperação aberto por um scanner de e-mail conta como "clique"; carrinhos sem pagamento não têm atribuição.

## Fotos nas avaliações (ReviewPhotos)
- **O que faz:** o cliente anexa fotos ao avaliar um produto; as miniaturas aparecem na avaliação aprovada.
- **Onde:** Motored > Reseñas. Ligar, máx. de fotos (3), máx. de MB por foto (5), mostrar fotos (sim). Desligado por padrão.
- **Fluxo:** o navegador valida (JPG/PNG/WebP) → o servidor revalida, reduz a 1600 px e remove EXIF/GPS → guarda na Biblioteca de
  mídia e na avaliação. Avaliação em spam não guarda fotos. Ao excluir a avaliação, as fotos são excluídas.
- **Limites:** 5 fotos por hora por IP; sem JavaScript a avaliação sai sem fotos; a exclusão por privacidade é feita pelo e-mail do autor.

## Galeria de fotos do produto (InstallGallery)
- **O que faz:** uma segunda galeria na página do produto, separada da nativa: fotos de pneus colocados em motos (escolhidas por produto) mais as fotos das avaliações aprovadas (com estrelas e filtros por origem).
- **Onde:** na edição do produto, caixa "Fotos de colocación" (seletor nativo da Biblioteca de mídia, reordenação com setas e prévia da legenda); ajustes em Motored > Reseñas > Galería de fotos (posição: antes das abas por padrão, abaixo das abas, como aba ou `[motored_install_gallery]`, quantidade de miniaturas e botão para sincronizar avaliações antigas).
- **Fluxo:** mostra filtros rápidos ("Todas", "Instalaciones", "Reseñas"), miniaturas com "+N" e abre um `<dialog>` nativo centralizado em tamaño `large` (nunca o original), bloqueando lightboxes do tema, com setas, swipe e atalho para a avaliação.
- **Desempenho:** produto sem fotos = 0 consultas, 0 opções lidas e 0 arquivos; com fotos = 1 CSS dedicado + 1 script (`defer`, ~3 KB). As fotos novas de avaliações passam pelo `ImageProcessor` compartido (WebP quando suportado, EXIF removido e apenas 3 sub-tamanhos).

## Otimizador de imagens (ImageOptimizer)
- **O que faz:** comprime, redimensiona, remove metadados EXIF/IPTC e gera sub-tamanhos WebP nos novos uploads usando filtros nativos do WordPress, além de otimizar a Biblioteca de mídia existente em lotes em segundo plano (Action Scheduler).
- **Onde:** WooCommerce > Motored > Imágenes (estatísticas da biblioteca, limites, conversão WebP, exclusão de tamanhos 1536/2048 e controles de escaneamento/prueba, iniciar, retomar e cancelar) + linha de estado em Motored > Estado.
- **Fluxo seguro para ERP:** por padrão otimiza os arquivos existentes in-place mantendo nomes e URLs intactos (não quebra links sincronizados com o ERP), nunca substitui uma imagem por um arquivo maior e oferece modo de teste (dry-run) antes de alterar arquivos em disco.
- **Desempenho:** não carrega nem registra nada nas páginas públicas da loja (0 consultas, 0 hooks e 0 arquivos para visitantes).

## Pedido de avaliação (ReviewRequests)
- **O que faz:** um único WhatsApp após a compra pedindo para avaliar os produtos ainda não avaliados (e, opcional, a loja).
- **Onde:** Motored > Reseñas (status gatilho, dias, link da loja, máx. de produtos) e a caixa "Review request" no pedido (enviar agora).
- **Fluxo:** pedido *concluído* → job daqui a 7 dias (dentro da janela 09–21) → no envio pula se foi reembolsado, mudou de status,
  o número pediu descadastro, já avaliou tudo ou passou do limite por número. Inclui link de descadastro próprio.
- **Padrões:** desligado; 7 dias; até 3 produtos.
- **Limites:** um pedido de avaliação por pedido, para sempre; "já avaliou" é detectado por usuário ou e-mail de cobrança.

## Planos de pagamento (PaymentPlans)
- **O que faz:** o preço do ERP é o preço de 6 cuotas sin interés; cada plano (transferência/efectivo -10%, 3 cuotas -5%, 6 cuotas 0%, 9 cuotas +10%, 12 cuotas +20%) ajusta esse preço.
- **Onde:** Motored > Planes de pago (interruptor geral e tabela editável de planos). Vitrine: linha "6 cuotas sin interés de $X" + link "Ver todos los medios de pago" (janela com todos os planos). Checkout clássico com Mercado Pago Checkout Pro: seletor de plano e taxa nativa (desconto negativo, acréscimo positivo, sem imposto).
- **Regras:** descontos mostram "% OFF"; acréscimos nunca mostram a porcentagem. A base no checkout é produtos após cupons + impostos, sem frete. O plano fica gravado no pedido (`_motored_plan_*`).
- **Limite no Mercado Pago (parte B):** ao criar a preferência do Checkout Pro, o plugin limita as parcelas ao máximo do plano (plano 3 nunca oferece 6; plano cash sem cartão de crédito/débito; dinero en cuenta sempre permitido; "Cuotas sin Tarjeta" (`consumer_credits`) é excluído nos planos com o ajuste "Excluir Cuotas sin Tarjeta (consumer_credits)" ligado (padrão LIGADO, coluna da tabela de planos; desligado, o id não é enviado e a reconciliação não o trata como divergência) — id e aceitação pelo MP ainda por verificar, VERIFY #86). Se o limite não puder ser aplicado ou o total dos itens não bater com o pedido, o pagamento é **bloqueado** (mensagem ao cliente, nota privada e log) — nunca sai uma preferência sem limite. Depois do pagamento, confere parcelas, crédito do MP (em plano com menos de 12 parcelas) e valor com o plano; se divergir, o pedido vai para *on-hold* e recebe a marca `_motored_plan_mismatch`: só há nota privada e e-mail ao administrador — o cliente NÃO recebe os avisos de OrderNotifications e a Recovery do pedido é parada (nota "Recuperación pausada por revisión de plan"). Nada é cancelado nem reembolsado. Motored > Status mostra "Integración con Mercado Pago: OK / Revisar integración" (versão validada: 8.11.1).
- **Padrões / limites:** desligado; Checkout de Blocos fica para depois. Avisa se o Mercado Pago tem desconto/comissão ou menos parcelas que o maior plano.

## Compatibilidade, Mi Garage e filtros (vitrine)
- **O que faz:** o cliente escolhe a moto (marca → modelo → ano → versão) e a loja mostra quais pneus servem: selo nos cards, banner na ficha do produto, aba "Compatibilidad", barra `?moto=` com as medidas de fábrica e filtro por posição. Mi Garage guarda até 5 motos (local para visitante, na conta para logado) e permite trocar a moto ativa.
- **Onde:** Motored > Compatibilidad (ajustes) e Productos > Compatibilidad (catálogo de motos). Shortcodes `[motored_compat_selector]`, `[motored_compat_list]`, `[motored_buscador]`, `[motored_filtros]`; Minha conta > Mi Garage.
- **Regras (revisão 2026-11-20):** a ficha do produto sempre diz a verdade sobre a moto ativa ("No coincide con tu …" com as medidas de fábrica); "Kit completo" só para produtos kit (pneu que serve nas duas rodas = "Delantero / Trasero"); com `?moto=` sem resultados aparece a barra com "Quitar filtro"; resultados ordenados do melhor encaixe (original → alternativa → equivalente) quando o cliente não escolheu outra ordenação; convite "Ver solo las cubiertas que le quedan" na loja; trocar de moto direto na barra; sugestão do par (dianteiro ↔ traseiro); remover moto com "Deshacer"; filtros laterais aplicados com "Aplicar filtros (N)" (sem recarregar a cada clique); busca ignora acentos, espaços e hífens.
- **Independente do tema:** só hooks e blocos nativos do WordPress/WooCommerce (tema clássico como Flatsome/fork e temas de bloco); cor de destaque via ajuste ou variável CSS `--motored-accent-color`.
- **Padrões / limites:** desligado por padrão; produtos simples (incluindo kits). Eventos de analítica (`dataLayer`) desligados por padrão. Suporte a tema de bloco ainda por verificar na staging (VERIFY #115).

## Experiência administrativa (AdminExperience)
- **Na loja Motored:** o MU-plugin fixa o menu Comercial, a barra e o painel com sete seções, inclusive
  `Productos más vendidos` por unidades líquidas. Nem administradores editam essa configuração pelo painel.
  O filtro de datas é temporário. As instruções de configuração abaixo valem para instalações sem essa política.
- **O que faz:** deixa o painel do WordPress focado na loja: tira do menu lateral o que você não usa, simplifica o
  Escritorio e a barra de administração. Não apaga entradas, comentários, portfólio, produtos nem
  pedidos, não muda permissões e as telas continuam abrindo pelo endereço para quem tem permissão.
- **Onde:** Motored > Experiencia administrativa (só administradores — `manage_options`).
- **Padrões:** desligada (instalar ou atualizar o plugin não muda nada). Ao marcar "Activar experiencia administrativa
  Motored", somem do menu Entradas, Comentarios generales e Portfolio; o resto fica. A barra é configurada separadamente.
- **Tipo de escritorio:** `Original` mantém o painel nativo; `Simplificado` preserva a seleção anterior de caixas;
  `Motored` adiciona, para operadores autorizados, resumo e gráfico de vendas, estados atuais, estoque, pedidos
  recentes e atalhos. Escolha o período padrão e as seções. No painel, `Personalizado` aceita até 90 dias.
  O período afeta só vendas, pedidos históricos e ticket líquido. O estoque e os estados continuam atuais.
  Se Analytics estiver sincronizando, confira novamente mais tarde. Voltar a `Original` preserva a navegação.
- **Organización del menú administrativo:** `Original` mantém a ordem nativa (padrão também para quem já usa a Fase 1);
  `Comercial` ordena os itens conhecidos por grupos Gestión comercial / Tienda online / Motored / Sistema;
  `Personalizada` permite escolher grupo, prioridade e título dos itens conhecidos. Só roda com ativação explícita e
  usa os filtros nativos de ordem do WordPress. Menus desconhecidos de plugins continuam registrados e preservam sua
  ordem relativa.
- **WooCommerce:** Pedidos, Productos, Clientes, Cupones, Valoraciones, Informes/Analytics, Marketing e Ajustes seguem
  nas telas nativas. Não é criado um atalho duplicado de Pedidos: WooCommerce decide URL, HPOS, permissões, contadores
  e navegação ativa. O modo Comercial não move nem recria submenus.
- **Comentários:** só some o menu "Comentarios". As avaliações de produtos continuam em Productos > Valoraciones, com
  moderação, e os clientes continuam avaliando.
- **Barra:** muda só dentro do painel; a barra que aparece na loja fica igual. "+ Nuevo" passa a abrir um produto novo.
- **Voltar ao original:** desmarque o interruptor, use "Restaurar administración original" (volta só as opções desta
  seção ao padrão) ou desative o plugin. Se esconder o menu WooCommerce, um link "Experiencia administrativa" aparece em
  Escritorio para você sempre poder voltar.
- **Limites:** grupos organizam a ordem, sem cabeçalhos visuais fictícios; WordPress não expõe uma API nativa de título
  de grupo. Uma experiência igual para todos os usuários (por perfil fica para uma fase futura).

## Estado por funcionalidade
| Funcionalidade | Estado |
|---|---|
| Base: módulos por contexto, opções, migrações, ativar/desativar/desinstalar | implementado + coberto por testes |
| Tela de ajustes Motored (WooCommerce) | implementado, depende de staging |
| WhatsApp: fila, limites, disjuntor, tentativas, prioridade | implementado + coberto por testes |
| WhatsApp: interruptor geral, modo de prueba e lista permitida | implementado + coberto por testes |
| WhatsApp: conexão real com o WAHA (envio, "digitando", checagem do número) | implementado, depende de staging |
| Avisos de pedido (fila → texto → nota no pedido) | implementado + coberto por testes |
| Avisos de pedido com gateway real (Mercado Pago) | implementado, depende de staging |
| Recuperação de carrinhos: captura, sequência, expiração | implementado + coberto por testes |
| Captura no checkout clássico e de Blocos | implementado, depende de staging |
| Recuperação de pedidos pendentes/falhados/em espera | implementado + coberto por testes |
| Links de recuperação e de descadastro | implementado, depende de staging |
| E-mails de recuperação (templates do WooCommerce) | implementado, depende de staging |
| Fotos nas avaliações: validação, limites, exclusão | implementado + coberto por testes |
| Fotos nas avaliações: formulário e miniaturas em cada tema | implementado, depende de staging |
| Pedido de avaliação | implementado + coberto por testes |
| Planos de pagamento: cálculo, validação, taxa | implementado + coberto por testes |
| Planos de pagamento: vitrine, seletor no checkout clássico | implementado, depende de staging |
| Planos x Mercado Pago: limite de parcelas, bloqueio, reconciliação | implementado + coberto por testes; depende da sandbox do MP |
| Galeria de instalações + fotos de avaliações (`InstallGallery`) | implementado + corrigido (posicionamento, lightbox isolado, filtros e backfill); depende de staging |
| Otimizador de imagens (`ImageOptimizer` + `ImageProcessor`) | implementado + coberto por testes; depende de staging |
| Experiência administrativa (menu, Escritorio, barra, restaurar) | implementado + coberto por testes; verificado no ambiente local; depende de staging |
| Receber respostas dos clientes; WhatsApp com imagem/botões | pendente |
| Caixa de consentimento (decisão: não nesta fase) | pendente |

## O que testar primeiro na staging (docs/VERIFY.md, do mais ao menos arriscado)
1. **#55** — status finais do Mercado Pago (aprovado/pendente/em análise/recusado/abandonado): base de tudo na recuperação.
2. **#49** e **#50** — criação do pedido (status inicial, hooks) e o que conta como "pago"/link de pagamento.
3. **#51** — cancelamento automático por cron vs. cancelamento manual (para a sequência só no manual).
4. **#37** — hooks de criação de pedido no checkout clássico e de Blocos (convertem o carrinho).
5. **#38** — sessão do cliente estável da captura até o pedido.
6. **#56** — consultas por evento de pedido (orçamento de desempenho) e captura pulada com pedido ativo.
7. **#22** e **#28** — endpoints e erros reais do WAHA (envio, sessão parada, 5xx): definem retentativa e disjuntor.
8. **#45** — links de recuperação/descadastro (um scanner não deve descadastrar ninguém).
9. **#58** — chave `wp_salt` estável (tokens dos links) após limpar o cache.
10. **#62** e **#63** — fotos: envio multipart pelo JS e remoção de EXIF/limites de upload (PHP e nginx).
