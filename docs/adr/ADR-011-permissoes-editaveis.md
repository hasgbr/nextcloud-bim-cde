# ADR-011 — Permissões por papel e área editáveis pelo administrador da obra

- **Status:** proposto (2026-12-17)

## Contexto
Até a 0.5.1, a aba **Permissões** das obras ISO era só leitura (etapa 1.7: "matriz somente leitura gerada do modelo"). Os shares eram fixos: `Obra/` para todos os membros (leitura), Publicado para os leitores, o WIP de cada equipe para o grupo da equipe e Gestão e Referência com escrita para o grupo `bimcde-<id>-gestao` (admin e lead). O usuário pediu que o administrador da obra possa editar a matriz, inclusive fora de Gestão e Referência, desde que mudanças nas outras áreas mostrem um alerta e exijam confirmação expressa.

Restrições da camada 1 (shares nativos de grupo): um share só **soma** permissões; o share de `Obra/` dá leitura de todas as áreas a todos os membros que não são leitores; os papéis `appointing`, `team_lead` e `team_member` estavam todos no mesmo grupo (`membros`), então não havia como dar algo a um só deles.

## Opções consideradas
1. **Só Gestão e Referência, por papel.** Preserva o ISO-05 e o ISO-06, mas não atende o pedido.
2. **Tudo editável, com confirmação nas áreas sensíveis** (escolhida pelo usuário).
3. **Uma chave simples** ("só a gestão" ou "todos escrevem") em Gestão e Referência.
4. Para permitir também **retirar** a leitura que o share de `Obra/` dá: trocar o share único por um share por área ou usar a máscara (camada 2) em obras ISO. Descartado: muda a montagem que todos os usuários veem e, no caso da máscara, é *fail-open* (R-11).

## Decisão
- Opção 2. Células editáveis: Gestão, Compartilhado, Publicado, Arquivado, Referência e "WIP das outras equipes", para todos os papéis, com os níveis `none`, `read` e `write` (ler, alterar, criar, excluir; nunca compartilhar).
- **Limites fixos** (a célula só aceita níveis a partir do mínimo):
  - quem não é leitor sempre lê as áreas de `Obra/` (vem do share de `Obra/`);
  - o leitor sempre lê o Publicado;
  - o `admin` sempre escreve em Gestão e Referência (não se tranca fora);
  - o WIP da própria equipe continua com escrita para a equipe (não editável).
- **Grupos de papel** `bimcde-<id>-papel-<papel>`, com todos os participantes daquele papel (diretos ou por grupo). Cada célula acima do que os shares fixos dão vira um share do grupo do papel na pasta da área (no WIP alheio, um share em cada pasta de equipe). Só existem os grupos de papel que têm algum share.
- O padrão (nada gravado) reproduz o modelo anterior: admin e lead escrevem em Gestão e Referência. O antigo grupo `gestao` deixa de ser usado; o `repair` (e portanto a reconciliação do `post-migration`, ADR-010) cria os shares de papel, remove os shares do grupo `gestao` e o próprio grupo.
- A configuração fica em `bimcde_projects.settings['area_permissions']` (só as células diferentes do padrão). A edição grava a configuração e aplica pelo mesmo `RepairService`, então criação, reparo, reconciliação e edição seguem uma única tabela.
- **Áreas sensíveis** (Compartilhado, Publicado, Arquivado e WIP das outras equipes): a interface abre um diálogo de alerta com uma caixa "Entendo os riscos" e o servidor recusa (400) sem `confirmed=true`. A auditoria `project.permissions_changed` registra papel, área, nível anterior, nível novo e se houve confirmação.
- Só o administrador da obra edita, só em obra ISO ativa. Obra encerrada: 409.

## Consequências
- Escrita em Compartilhado, Publicado ou Arquivado permite alterar ou excluir arquivos fora do fluxo de revisão. Isso quebra a garantia do ISO-06 para a obra: a verificação de integridade (ADR-008) aponta as alterações, mas não as impede. Leitura do WIP alheio contraria o ISO-05.
- A escrita concedida a uma área aparece numa montagem própria da área (ex.: `<Obra> – Gestão`, `<Obra> – 02_PUBLICADO`); na árvore `<Obra> – CDE` a mesma pasta continua só leitura, porque o Nextcloud aplica a permissão de cada montagem. É o mesmo comportamento que Gestão e Referência já tinham.
- Mais grupos gerenciados por obra (até seis de papel). O nome exibido traz só o código da obra (R-10).
- O `access:check` e o simulador já explicam o acesso pelos shares gravados; os novos tipos `shared` e `archived` entram na mesma tabela.
