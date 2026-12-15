# Lista de QA manual do aplicativo instalado (v0.5.1-beta.1)

Roteiro para quem recebe o pacote `bimcde-<versão>.tar.gz` e quer **conferir à mão** se o CDE BIM funciona numa instância Nextcloud 35 já instalada. Complementa os testes automáticos (unit, servidor, e2e): aqui se testa o que só um humano percebe, como texto cortado, mensagem confusa, fluxo estranho e comportamento nos clientes reais.

**Como usar**

- Um teste por linha. Marque `[x]` quando o resultado esperado ocorrer; senão anote em **Obs.** (o que aconteceu, captura de tela, hora) e abra um apontamento no repositório.
- A coluna **Quem** é o papel da conta que executa o passo. Troque de conta (janela anônima ou outro navegador) a cada mudança.
- Os blocos são independentes, mas **A → B → C** devem ser feitos na ordem (instalação, contas, obra). Os demais usam a obra `QA1` criada em C.
- Use só dados fictícios: obra `QA1` / "Obra Exemplo QA", e-mails `@example.test`, arquivos de `tests/fixtures/` (IFC e PDF pequenos) ou arquivos sem valor. **Nunca** use dados reais de clientes, obras ou pessoas, nem coloque o texto de normas no sistema.
- Sinalização: 🔴 bloqueia a release · 🟠 grave, corrigir logo · 🟡 incômodo · ⚪ cosmético. Sem ícone = 🟠.
- Registre o resultado em `docs/test-reports/qa-manual-<AAAA-MM-DD>.md` (modelo no fim) **fora de commits que tragam dados reais**.

**Ambiente de referência**

| Item | Valor |
|---|---|
| Nextcloud | 35.0.x, PHP 8.3–8.5, banco real (PostgreSQL recomendado) |
| Cron | do sistema, a cada 5 minutos (modo "Cron") |
| Navegadores | Firefox e Chromium atuais; um terceiro (Safari ou Edge) só nos blocos K e L |
| Clientes | cliente desktop Nextcloud (sync) e, se possível, o app móvel |
| E-mail | servidor SMTP de teste que captura mensagens (não use caixas reais) |
| Idiomas | uma conta em **pt_BR** e outra em **en** (a letra do estado muda: `C01` × `S01`) |

**Contas de teste** (crie por `occ user:add`; senhas só da instância de teste)

| Conta | Idioma | Papel na obra `QA1` |
|---|---|---|
| `qa_admin` | pt_BR | administrador do Nextcloud |
| `qa_gestor` | pt_BR | Administrador do CDE (cria a obra) |
| `qa_coord` | en | Parte fornecedora líder |
| `qa_contrat` | pt_BR | Parte requerente |
| `qa_arq_lider` | pt_BR | Líder da equipe ARQ |
| `qa_arq` | en | Membro da equipe ARQ |
| `qa_ele_lider` | pt_BR | Líder da equipe ELE |
| `qa_ele` | pt_BR | Membro da equipe ELE |
| `qa_leitor` | pt_BR | Leitor |
| `qa_externo` | pt_BR | **sem** participação em nenhuma obra |

---

## A. Instalação e atualização (administrador do servidor)

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| A1 🔴 | Baixar o pacote e o `.sha256` da release e rodar `sha256sum -c` | `bimcde-<versão>.tar.gz: OK` | admin do servidor | [ ] | |
| A2 🔴 | Extrair em `custom_apps/` e ajustar o dono (guia de instalação, seção 3) | Pasta `custom_apps/bimcde/` existe; o pacote **não** contém `tests/`, `dev/`, `node_modules/`, `.git`, `docs/test-reports/` | admin do servidor | [ ] | |
| A3 🔴 | `occ app:enable bimcde` | "bimcde enabled", sem erro nem aviso de migração | admin do servidor | [ ] | |
| A4 | Abrir **Aplicativos › Seus aplicativos** | O CDE BIM aparece ativo, com nome e descrição traduzidos | `qa_admin` | [ ] | |
| A5 | Abrir **Administração › Visão geral** | Os avisos do CDE BIM (conta de serviço, retenção, backup) aparecem **antes** da configuração, com texto claro | `qa_admin` | [ ] | |
| A6 🔴 | Após o `app:enable`, conferir a conta de serviço (`occ user:info cde`) e abrir **Administração › CDE BIM** | Conta `cde` criada sozinha, sem e-mail, no grupo `bimcde-protegidos`; a tela mostra "existe e está protegida" | admin do servidor | [ ] | |
| A6b | Em instância com uma conta `cde` **já existente** (de pessoa de teste), ativar o app | A conta **não** é alterada (a senha dela continua valendo); a tela oferece "Proteger a conta" só depois de confirmar a caixa | admin do servidor | [ ] | |
| A6c | Na tela, **Definir a retenção recomendada** e **Salvar** um grupo em "Quem pode criar obras" | Estados viram verdes; `occ config:system:get trashbin_retention_obligation` mostra `90, 365`; membros do grupo veem "Nova obra" | `qa_admin` | [ ] | |
| A6d | `occ bimcde:setup --creators=<grupo> --retention` duas vezes | Segunda execução não altera nada ("já é segura") e termina em "Configuração concluída." | admin do servidor | [ ] | |
| A6e | Usuário comum abre `/settings/admin/bimcde` e chama `GET /apps/bimcde/api/v1/setup` | 403; nenhuma informação da conta | `qa_arq` | [ ] | |
| A7 | Tentar entrar na interface web com a conta `cde` (criada em A6) | Login recusado com mensagem; nenhuma sessão criada | — | [ ] | |
| A8 | Configurar `project_creators` e a retenção `90, 365` (guia, seção 4) | Setup checks de retenção ficam verdes | admin do servidor | [ ] | |
| A9 | Abrir `occ list \| grep bimcde` | Comandos `bimcde:*` listados e com `--help` em pt_BR e en conforme o locale | admin do servidor | [ ] | |
| A10 | Modo de tarefas: confirmar "Cron" e rodar `occ background-job:list \| grep -i bimcde` | Jobs do app listados (prazos, integridade, retomada de revisão/pacote/encerramento) | admin do servidor | [ ] | |
| A11 🔴 | **Atualização:** em instância com versão anterior e obra de teste, seguir a seção 5 do guia (modo de manutenção, trocar a pasta, `occ upgrade`) | Sem erro; a obra de teste e seus arquivos continuam; a aba CDE continua funcionando | admin do servidor | [ ] | |
| A12 | Após A11, reiniciar o servidor web e abrir `/apps/bimcde/` | Rotas novas funcionam (sem 404 nem página em branco) | `qa_gestor` | [ ] | |
| A13 | `occ app:disable bimcde` e abrir os arquivos da obra no Arquivos | Arquivos e compartilhamentos continuam acessíveis; nada foi apagado. Reativar com `app:enable` | admin do servidor | [ ] | |
| A14 | Tentar `occ app:remove bimcde` **somente numa cópia descartável** | Documentar o que acontece com as tabelas `oc_bimcde_*` (o guia deve dizer o que fica) | admin do servidor | [ ] | |

## B. Conta dona e proteções

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| B1 🔴 | Tentar excluir `cde` em **Usuários** (interface) | Bloqueado com a mensagem de conta protegida; conta e arquivos intactos | `qa_admin` | [ ] | |
| B2 🔴 | Tentar `occ user:delete cde` | Recusado com a mesma mensagem; nenhum arquivo apagado | admin do servidor | [ ] | |
| B3 | Tentar excluir `cde` pela API OCS provisioning (`DELETE /ocs/v2.php/cloud/users/cde`) | 403/erro com mensagem; conta intacta | `qa_admin` | [ ] | |
| B4 | Conferir que os admins receberam notificação e há auditoria da tentativa | Sino do `qa_admin` com o aviso; registro na auditoria | `qa_admin` | [ ] | |
| B5 🔴 | **Só em instância descartável:** `occ bimcde:protection:unlock cde --reason "teste"` e `confirm` com o código; excluir; tentar excluir de novo | Uma exclusão liberada; a segunda é bloqueada de novo | admin do servidor | [ ] | |
| B6 | Gerar app password para `cde` (**Segurança**, ou via OCS) | Recusado ou ignorado pelo app; setup check acusa se existir | `qa_admin` | [ ] | |
| B7 | Ativar o app *User retention* (se disponível) sem excluir o grupo `bimcde-protegidos` | Setup check de retenção de usuários avisa | `qa_admin` | [ ] | |
| B8 | Conferir backup: `occ bimcde:backup:mark-verified` e rever o setup check | Aviso de backup some e mostra a data | admin do servidor | [ ] | |

## C. Obras, equipes, membros e permissões

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| C1 | Abrir **CDE BIM** no menu de apps | Lista de obras vazia, texto de estado vazio, tudo em pt_BR | `qa_gestor` | [ ] | |
| C2 | Abrir o mesmo endereço com `qa_externo` | Página abre, mas **sem** botão "Nova obra" e sem obras | `qa_externo` | [ ] | |
| C3 🔴 | **Nova obra** (assistente de 5 passos): código `QA1`, nome "Obra Exemplo QA", template ISO pt_BR, equipes ARQ/EST/ELE/HID, **mais** uma equipe extra `MEC` | Cada passo valida (código com minúscula ou 1 letra é recusado com mensagem); no fim a obra aparece na lista com o papel "Administrador do CDE" | `qa_gestor` | [ ] | |
| C4 | Criar de novo `QA1` | Erro claro "código já existe"; nada duplicado (conferir grupos e pastas) | `qa_gestor` | [ ] | |
| C5 🔴 | Em **Membros**, adicionar todas as contas da tabela acima nos papéis indicados | Cada uma aparece na tabela; contas de equipe exigem equipe | `qa_gestor` | [ ] | |
| C6 | Adicionar um **grupo** do Nextcloud como membro | Os integrantes do grupo ganham acesso; remover um deles do grupo tira o acesso na hora seguinte | `qa_gestor` | [ ] | |
| C7 | Encerrar a participação de um membro **sem motivo** | Recusado: o motivo é obrigatório | `qa_gestor` | [ ] | |
| C8 | Encerrar a participação de `qa_leitor` com motivo; ligar "Mostrar participações encerradas" | Linha some da lista ativa e aparece no histórico; `qa_leitor` perde o acesso (testar F1) | `qa_gestor` | [ ] | |
| C9 | Reincluir `qa_leitor` | Volta a ter acesso; histórico mostra as duas participações | `qa_gestor` | [ ] | |
| C10 | **Permissões**: conferir a matriz papel × área | Valores coerentes com o guia (`docs/permissions.md`); matriz rola e recebe foco pelo teclado | `qa_gestor` | [ ] | |
| C11 🔴 | Simulador: `qa_ele` no caminho do WIP da ELE, do WIP da ARQ e da área Compartilhado | ELE: edita; ARQ: sem acesso; Compartilhado: só leitura | `qa_gestor` | [ ] | |
| C12 | `qa_ele` abre a obra | Vê só as abas permitidas; **não** vê "Adicionar membro" nem Auditoria | `qa_ele` | [ ] | |
| C13 | Adicionar equipe `ELE2` depois de criada a obra | Pasta WIP, grupo e compartilhamento criados; a equipe aparece nos seletores | `qa_gestor` | [ ] | |
| C14 | Aba **Auditoria** | Lista paginada com os eventos de C3 a C13, ator e hora corretos | `qa_gestor` | [ ] | |
| C15 | Conferir o nome dos grupos `bimcde-*` em **Usuários** | Mostram só o código `QA1`, não o nome da obra (não vaza no autocompletar) | `qa_admin` | [ ] | |

## D. Pastas, nomes de arquivo e Arquivos (Files)

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| D1 🔴 | No Arquivos, abrir a pasta `CDE/` da conta | Pontos de montagem `QA1 – CDE`, `QA1 – Em andamento – ARQ` etc., iguais entre colegas | `qa_arq` | [ ] | |
| D2 🔴 | Conferir o que cada conta enxerga no Arquivos | ARQ: WIP da ARQ e CDE; **sem** WIP de ELE; ELE: WIP de ELE; leitor: só `QA1 – Publicado`; externo: nada | cada conta | [ ] | |
| D3 | **Nomes de arquivo**: conferir o nome `QA1-ARQ-ZZ-ZZ-M3-A-0001.ifc` | Aceito (ou erros por campo, conforme a convenção da obra) | `qa_arq` | [ ] | |
| D4 | Conferir nomes inválidos (faltando campo, código fora da lista, espaço, caractere proibido) | Todos os problemas listados de uma vez, com o nome do campo | `qa_arq` | [ ] | |
| D5 | Editar a convenção (delimitador, campo obrigatório, lista de códigos) | Salvo; a conferência passa a usar a regra nova; membros comuns **não** veem o editor | `qa_gestor`, `qa_arq` | [ ] | |
| D6 | Importar uma tabela de classificação CSV `código;descrição` fictícia | Códigos aparecem no seletor com busca; arquivo com erro é recusado com a linha | `qa_gestor` | [ ] | |
| D7 | Colocar um arquivo no WIP da ARQ pela web e pelo cliente desktop | Ambos sincronizam; o outro membro da ARQ vê o arquivo | `qa_arq` | [ ] | |
| D8 🔴 | Tentar criar, editar e apagar arquivos em `01_COMPARTILHADO` | Web: botões ausentes ou desabilitados; WebDAV/cliente: 403; nada muda no servidor | `qa_arq` | [ ] | |
| D9 | Editar localmente um arquivo da área compartilhada e sincronizar | O servidor **não** muda; o cliente avisa ou restaura; nenhum arquivo é apagado | `qa_arq` (desktop) | [ ] | |
| D10 | Excluir um arquivo do WIP da ARQ | Vai para a lixeira; o líder o restaura na **Lixeira da obra** | `qa_arq`, `qa_arq_lider` | [ ] | |
| D11 | Aba **CDE** na sidebar de um arquivo do WIP | Mostra obra, área "Em andamento – ARQ", equipe e papel | `qa_arq` | [ ] | |
| D12 | Aba **CDE** num arquivo pessoal fora de obra | Estado vazio "Fora de obra CDE", sem erro no console | `qa_externo` | [ ] | |

## E. Fluxo de revisão (decisão A): enviar, aprovar, rejeitar, devolver

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| E1 🔴 | Enviar para revisão um arquivo de nome válido, adequação "Para coordenação" | Pedido criado; passa de "Congelando…" para "Aguardando a decisão" | `qa_arq` | [ ] | |
| E2 🔴 | Editar o arquivo no WIP **depois** do envio | A revisão continua com o conteúdo enviado (baixar o congelado e comparar) | `qa_arq` / `qa_arq_lider` | [ ] | |
| E3 | Enviar o mesmo nome de novo enquanto há pedido aberto | Mensagem "já está em revisão"; nada duplicado | `qa_arq` | [ ] | |
| E4 | Enviar arquivo com nome inválido | Recusado; a mensagem diz qual campo corrigir | `qa_arq` | [ ] | |
| E5 | Enviar um arquivo de **outra** equipe (nome já usado pela ELE) | Mensagem "já existe um contêiner com este ID, de outra equipe" | `qa_arq` | [ ] | |
| E6 | Abrir **Revisões** como membro comum e como líder | Membro vê só o pedido próprio, sem botões de decisão; líder vê a fila da equipe | `qa_arq`, `qa_arq_lider` | [ ] | |
| E7 🔴 | Líder tenta **aprovar o próprio** envio | Recusado (autoaprovação desligada); a mensagem explica | `qa_arq_lider` | [ ] | |
| E8 | Janela de aprovação: ler o checklist | Verificações automáticas (nome, metadados, tamanho, checksum, esquema do IFC) e critérios por categoria; critério obrigatório não marcado impede aprovar | `qa_arq_lider` | [ ] | |
| E9 🔴 | Líder da ARQ aprova um envio de `qa_arq` | Arquivo em `01_COMPARTILHADO/ARQ`, somente leitura; revisão `C01` (pt) | `qa_arq_lider` | [ ] | |
| E10 🔴 | Mesmo arquivo visto por `qa_arq` (en) | Mostra `S01 — Shared`; tooltip/busca aceitam também `C01` | `qa_arq` | [ ] | |
| E11 | Rejeitar outro envio **sem motivo** | Recusado; com motivo e alterações pedidas: autor notificado; nada compartilhado mudou | `qa_arq_lider` | [ ] | |
| E12 | Cancelar um pedido aguardando decisão | Autor e líder conseguem; pedido some da fila; auditoria registra | `qa_arq` | [ ] | |
| E13 🔴 | Líder da **ELE** tenta decidir pedido da ARQ (abrir a URL/ID diretamente) | 403/404; nada muda | `qa_ele_lider` | [ ] | |
| E14 | Segunda versão: alterar e reenviar; aprovar | `C02`; a `C01` foi para `03_ARQUIVADO/ARQ/<ID>/C01/` antes da troca | `qa_arq`, `qa_arq_lider` | [ ] | |
| E15 | Linha do tempo da aba CDE | Todos os eventos, ator, data, decisão, comentário e checksum, em ordem | `qa_arq` | [ ] | |
| E16 | **Devolver ao trabalho em andamento** | Revisão compartilhada continua como histórico; contêiner mostra a próxima revisão em andamento (ex.: `C03.01`) | `qa_arq_lider` | [ ] | |
| E17 🟡 | Enviar um arquivo grande (acima do limite `review_async_bytes`, padrão 50 MB, ex.: ~60 MB) | Fila assíncrona: "Congelando…" → "Aguardando a decisão" (precisa de cron); aprovar mostra "Compartilhando…" e conclui | `qa_arq`, `qa_arq_lider` | [ ] | |
| E18 | Duas pessoas clicam em **Aprovar** quase ao mesmo tempo (duas abas) | Uma vence; a outra recebe mensagem de conflito; um único `C0n` | `qa_arq_lider` | [ ] | |
| E19 | Notificações no sino e e-mail dessas ações | Textos no idioma de cada destinatário; ninguém é notificado das próprias ações | todos | [ ] | |

## F. Segurança e acesso entre obras (testar sempre depois de E)

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| F1 🔴 | Abrir `/apps/bimcde/` e a obra `QA1` | Sem obra visível, sem dados vazados em nenhuma aba | `qa_externo` | [ ] | |
| F2 🔴 | Colar no navegador a URL do viewer com `?project=QA1&files=<id>` de um arquivo da obra | "Não encontrado" (sem pista da existência do arquivo) | `qa_externo` | [ ] | |
| F3 🔴 | Abrir `/index.php/apps/bimcde/` sem login | Redireciona para o login | anônimo | [ ] | |
| F4 | Participante encerrado (C8) acessa a obra | Perde a lista e os arquivos; mensagens neutras, sem vazar nomes | `qa_leitor` | [ ] | |
| F5 | Criar uma **segunda obra** `QA2` com outros membros; tentar acessar dados de `QA1` por URLs e IDs | Nada de `QA1` aparece; 403/404 | membro só de `QA2` | [ ] | |
| F6 | Comentário/título com `<script>alert(1)</script>` e `<img src=x onerror=alert(1)>` | Aparece como texto; nenhum script executa | `qa_arq` | [ ] | |
| F7 | Nome de arquivo com `../`, `%00`, emoji, 250 caracteres | Recusado ou tratado; sem erro 500 nem arquivo fora da pasta | `qa_arq` | [ ] | |
| F8 | Marcar a obra como sensível (`occ bimcde:project:sensitive`) e tentar criar link público de um arquivo do WIP | Criação do link recusada com mensagem | `qa_arq` | [ ] | |
| F9 | Encerrar a sessão em outra aba e tentar uma ação | Pede login; sem erro cru na tela (CSRF/sessão expirada tratada) | qualquer | [ ] | |
| F10 | Tentar compartilhar a pasta da obra (ou um arquivo dela) com um usuário de fora pela interface do Arquivos | Anotar o que a interface oferece: o compartilhamento não pode dar a `qa_externo` acesso além do que o app concede; conferir com `occ bimcde:access:check qa_externo QA1 <caminho>` | `qa_arq` | [ ] | |

## G. Pacotes de entrega (decisão B)

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| G1 | Aba **Pacotes** | Líder de equipe/admin/fornecedora líder veem; **leitor não vê a aba** | `qa_leitor`, `qa_coord` | [ ] | |
| G2 | **Novo pacote** com um contêiner compartilhado; editar e excluir o rascunho | Funciona enquanto rascunho | `qa_coord` | [ ] | |
| G3 🔴 | **Enviar para autorização** | Itens congelados (revisão, tamanho, checksum); contêiner fica reservado (não aprova nem devolve) | `qa_coord` | [ ] | |
| G4 | Alterar o arquivo compartilhado por fora e enviar um pacote com ele | Recusado: "não confere com o checksum registrado" | admin do servidor | [ ] | |
| G5 | Contêiner já em outro pacote em decisão | Mensagem clara; não entra no segundo pacote | `qa_coord` | [ ] | |
| G6 🔴 | Contratante tenta **autorizar** | Recusado (só a parte fornecedora líder autoriza) | `qa_contrat` | [ ] | |
| G7 | Rejeitar sem motivo | Recusado; com motivo funciona; itens liberados; nada compartilhado muda | `qa_coord` | [ ] | |
| G8 🔴 | Autorizar; depois **Aceitar e publicar** como contratante | Arquivo em `02_PUBLICADO/ARQ/` como `P01`; publicada anterior (se houver) arquivada antes | `qa_coord`, `qa_contrat` | [ ] | |
| G9 | Aceitar parcialmente (tentar pela interface) | Não existe; a decisão é do pacote inteiro | `qa_contrat` | [ ] | |
| G10 🔴 | Leitor abre **Publicado** | Vê o arquivo, somente leitura | `qa_leitor` | [ ] | |
| G11 | **Baixar relatório (PDF)** de um pacote | PDF abre; lista todos os IDs, revisões, `sha256`, decisões com quem e quando; idioma = idioma da obra, não de quem baixa (testar com `qa_arq` em en) | `qa_coord` | [ ] | |
| G12 | Visibilidade: contratante só vê pacotes que chegaram a ele; equipe vê os que incluem seus contêineres | Conforme `docs/packages.md` | `qa_contrat`, `qa_ele` | [ ] | |

## H. Arquivo, retenção e encerramento

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| H1 | Aba **Arquivo** como não administrador | Líderes só leem; botões de ação ausentes | `qa_arq_lider` | [ ] | |
| H2 | Arquivar um contêiner com motivo | Vai para o arquivo, somente leitura, histórico preservado | `qa_gestor` | [ ] | |
| H3 | Tentar arquivar contêiner com pedido de revisão ou pacote em andamento | Recusado, mensagem diz o motivo | `qa_gestor` | [ ] | |
| H4 | Alterar a cópia vigente por fora e tentar arquivar | Recusado: checksum não confere; nada arquivado | admin do servidor | [ ] | |
| H5 | Definir prazo de retenção (anos) e ver a tabela | Datas de fim corretas; situação "Dentro do prazo" / "Vence em breve" | `qa_gestor` | [ ] | |
| H6 | **Encerrar a obra** com pedidos/pacotes pendentes | Bloqueado, lista o que decidir | `qa_gestor` | [ ] | |
| H7 🔴 | **Encerrar a obra** (use uma obra descartável `QA3`) | Todos os compartilhamentos somente leitura para todos; WIP copiado ao arquivo; relatório final PDF na pasta de gestão | `qa_gestor` | [ ] | |
| H8 🔴 | Após o encerramento, tentar escrever como qualquer membro (web e WebDAV) | Sempre negado | todos | [ ] | |
| H9 | Obra encerrada: enviar para revisão, criar apontamento, criar pacote | Recusado com mensagem clara; leitura continua | `qa_arq` | [ ] | |
| H10 | Se o encerramento ficar incompleto (simular cron parado) | Aviso na página e botão **Concluir o encerramento** | `qa_gestor` | [ ] | |

## I. Plano de entregas (TIDP/MIDP) e troca de metadados

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| I1 | Adicionar entregável com ID previsto, equipe, estado-alvo, marco, data | Aparece na lista; não aceita duplicata para o mesmo ID e estado | `qa_gestor` | [ ] | |
| I2 🔴 | Aprovar um contêiner cujo ID está previsto para a mesma equipe | O item vira **Entregue** sozinho; ninguém marca à mão | `qa_arq_lider` | [ ] | |
| I3 | Contêiner com o mesmo ID de **outra** equipe | Item não vira entregue | — | [ ] | |
| I4 | Filtrar por equipe; exportar CSV e XLSX | Arquivos abrem em planilha; nome termina em `-MIDP` / `-TIDP-<equipe>`; acentos corretos | `qa_gestor` | [ ] | |
| I5 | Importar planilha com 1 erro | Simulação mostra a linha com erro e **nada é aplicado** | `qa_gestor` | [ ] | |
| I6 | Importar planilha válida | Simulação (criar/atualizar/sem mudança); aplicar cria os itens; datas conferem (cuidado com datas seriais do Excel) | `qa_gestor` | [ ] | |
| I7 | Membro comum tenta editar o plano | Só vê; sem botões | `qa_arq` | [ ] | |
| I8 | Aba **Metadados**: exportar CSV/XLSX | Registro com ID, título, estado, revisão (no idioma da obra), checksum, caminho | `qa_gestor` | [ ] | |
| I9 | Editar título e classificação na planilha; importar (simulação → aplicar) | Mostra antes → depois; aplicar altera só o permitido; ID alterado vira erro | `qa_gestor` | [ ] | |
| I10 | Não administrador tenta importar metadados | Sem o botão; chamada direta recusada | `qa_arq` | [ ] | |

## J. Auditoria e integridade

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| J1 | **Verificar integridade** da cadeia | Mensagem verde com a contagem de registros | `qa_gestor` | [ ] | |
| J2 🔴 | **Só em instância descartável:** alterar um registro de auditoria direto no banco e verificar de novo | Mensagem vermelha lista o registro adulterado; `occ bimcde:audit:verify` também acusa | admin do servidor | [ ] | |
| J3 | **Exportar trilha assinada** | JSON baixado; abre; contém registros e selos | `qa_gestor` | [ ] | |
| J4 | Relatório de participação de um membro (aba Membros) | CSV com o que fez, leu (se auditoria de leituras ligada), recebeu | `qa_gestor` | [ ] | |
| J5 | Ligar a auditoria de leituras; abrir/baixar arquivos; ver a trilha | Leituras registradas com quem e quando | `qa_gestor`, `qa_arq` | [ ] | |
| J6 🔴 | **Integridade dos arquivos:** alterar por fora (como a conta dona, em instância descartável) um arquivo de `02_PUBLICADO`; rodar `occ bimcde:integrity:verify QA1 --full` | Divergência acusada; auditoria crítica; notificação aos admins; aviso na sidebar do arquivo; cartão da aba Auditoria mostra o problema | admin do servidor | [ ] | |
| J7 | Restaurar o arquivo (versões/lixeira/backup) e verificar de novo | Aviso some | admin do servidor | [ ] | |
| J8 | Colocar um arquivo "órfão" (sem registro) na área publicada | Verificação acusa o órfão | admin do servidor | [ ] | |
| J9 | `occ bimcde:consistency:check` | Relatório só de leitura sem divergências na obra sã | admin do servidor | [ ] | |
| J10 | `occ bimcde:repair QA1 --dry-run` e depois sem `--dry-run` após apagar manualmente um grupo `bimcde-*` | Dry-run não altera nada; reparo recria o grupo e audita | admin do servidor | [ ] | |

## K. Apontamentos (BCF) e visualizador

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| K1 | Aba **Apontamentos** | Visível a todos menos o leitor | `qa_leitor`, `qa_ele` | [ ] | |
| K2 | **Novo apontamento** (título obrigatório, tipo, prioridade, responsável, prazo) | Número `QA1-0001` dado pelo servidor; sem título é recusado | `qa_ele` | [ ] | |
| K3 | Lista × Quadro; filtros (situação, responsável, "Atribuídos a mim"), busca por `QA1-0001` | Resultados corretos; mover cartão respeita a permissão | `qa_arq` | [ ] | |
| K4 | Quem altera o quê: responsável muda só a situação; autor edita tudo; terceiro só comenta; só admin exclui | Campos desabilitados quando sem permissão; chamada direta recusada | `qa_arq`, `qa_ele`, `qa_gestor` | [ ] | |
| K5 | Comentário com menção `@qa_arq` e Ctrl+Enter | Menção notifica a pessoa no idioma dela; HTML digitado aparece como texto | `qa_ele` | [ ] | |
| K6 | Editar o próprio comentário; líder exclui um comentário | Funciona; auditado | `qa_ele`, `qa_arq_lider` | [ ] | |
| K7 🔴 | Abrir um IFC pequeno (**Abrir no visualizador BIM**) | Modelo renderiza; sem erro de CSP/WASM no console; barra de progresso traduzida | `qa_arq` | [ ] | |
| K8 | Segunda abertura do mesmo IFC | Bem mais rápida (cache de fragments) | `qa_arq` | [ ] | |
| K9 | Ferramentas: orbitar, deslocar, zoom, vistas, perspectiva/ortográfica, enquadrar | Respondem sem travar | `qa_arq` | [ ] | |
| K10 | Selecionar elemento: Propriedades (GlobalId, Psets); árvore (ocultar ramo, olho intermediário); ocultar/isolar/mostrar tudo | Corretos | `qa_arq` | [ ] | |
| K11 | Cortes horizontal e vertical, "manter o outro lado"; medições de distância, área e volume | Valores plausíveis; vários cortes simultâneos | `qa_arq` | [ ] | |
| K12 | Federação: abrir 2 modelos juntos (ids separados por vírgula ou seletor) | Ambos carregam; descarregar um mantém o outro | `qa_arq` | [ ] | |
| K13 🔴 | Criar apontamento 3D com elemento selecionado e câmera; recarregar e abrir o ponto de vista | Câmera, seleção, cortes e visibilidade restaurados | `qa_ele` | [ ] | |
| K14 | Abrir o **PDF**: páginas, miniaturas, zoom, rotação, busca de texto | Funcionam; sem erro de worker/CSP | `qa_arq` | [ ] | |
| K15 | Marcação 2D (pino, retângulo, nuvem, seta, texto) na página 2; reabrir | Volta na página e posição certas, também após zoom/rotação | `qa_ele` | [ ] | |
| K16 | Comparar duas revisões de PDF/imagem | Sobreposição ou diferença visível | `qa_arq` | [ ] | |
| K17 | Exportar `.bcfzip` (3.0 e 2.1) e abrir num visualizador BCF de terceiros | Tópicos, comentários, câmera e imagem corretos | `qa_gestor` | [ ] | |
| K18 | Importar o `.bcfzip` de volta, com cada política de conflito (pular/sobrescrever/duplicar) | Relatório de importação coerente; importado marcado como tal | `qa_gestor` | [ ] | |
| K19 | Importar um `.bcfzip` inválido ou com caminhos `../` | Rejeitado com mensagem; nada gravado fora do app | `qa_gestor` | [ ] | |
| K20 | IFC grande (~100 MB, se disponível) | Abre, com aviso de tempo/memória; aba não trava | `qa_arq` | [ ] | |
| K21 | Usuário sem acesso ao arquivo abre o viewer pela URL | "Não encontrado" | `qa_externo` | [ ] | |

## L. Notificações, e-mail, Dashboard e prazos

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| L1 | Atribuir apontamento a `qa_arq` (en) e a `qa_ele` (pt) | Sino de cada um no próprio idioma; link abre o apontamento | — | [ ] | |
| L2 | Matriz de eventos (envio, aprovação, rejeição, pacote autorizado/aceito/rejeitado, membro adicionado/encerrado) | Destinatários conforme `docs/notifications.md`; **ninguém** é notificado da própria ação | todos | [ ] | |
| L3 | **Configurações pessoais › Notificações** | Tipos do CDE BIM listados e traduzidos; ligar/desligar stream e e-mail funciona | `qa_arq` | [ ] | |
| L4 | Enviar e-mails de atividade (`occ activity:send-mails`) | E-mail no idioma do usuário, sem texto cru nem placeholders | admin do servidor | [ ] | |
| L5 | Feed de **Atividade** | Mostra o **ator real** (não a conta de serviço) | `qa_arq` | [ ] | |
| L6 | Prazo de apontamento = amanhã; rodar o job de prazos duas vezes | Uma única notificação por tópico/dia (D-3, D-0 e vencido) | admin do servidor | [ ] | |
| L7 | **Dashboard** do Nextcloud: widget de apontamentos e pendências | Lista atribuídos a mim e prazos; link correto | `qa_arq` | [ ] | |
| L8 | Notificação de integridade (J6) chega só aos administradores | Conforme esperado; texto compreensível | `qa_gestor` | [ ] | |

## M. Interface, idiomas e acessibilidade

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| M1 | Percorrer todas as abas em pt_BR | Nenhuma string em inglês, chave crua (`bimcde.xxx`) nem texto cortado | `qa_gestor` | [ ] | |
| M2 | Percorrer todas as abas em en | Nenhuma string em português; letras `W/S/P/A` | `qa_arq` | [ ] | |
| M3 | Mesmo contêiner visto em pt e en | `C02` × `S02`; mesmo conteúdo; busca aceita as duas formas | ambos | [ ] | |
| M4 | Tema escuro e tema claro | Contraste legível; nenhum elemento "sumido" | qualquer | [ ] | |
| M5 | Janela estreita (~360 px) e zoom de 200% | Sem rolagem horizontal inútil; ações alcançáveis | qualquer | [ ] | |
| M6 | Navegar só com teclado (Tab, Enter, Esc) no assistente de nova obra, na janela de aprovação e na matriz de permissões | Foco visível e ordem lógica; Esc fecha modais; foco volta ao gatilho | qualquer | [ ] | |
| M7 | Leitor de tela (ou inspeção) nos botões só-ícone | Têm nome acessível | qualquer | [ ] | |
| M8 | Console do navegador durante todo o roteiro | Sem erros vermelhos de aplicação (avisos de terceiros são aceitáveis) | qualquer | [ ] | |
| M9 | Mensagens de erro (rede cortada, servidor lento) | Texto compreensível, sem stack trace; botão para tentar de novo quando couber | qualquer | [ ] | |
| M10 | Telas com muitos itens (50+ membros/apontamentos, listas longas) | Rolagem e desempenho aceitáveis (lembrar: paginação de listas é pendência conhecida) | `qa_gestor` | [ ] | |

## N. Demonstração ponta a ponta

Repetir de ponta a ponta o roteiro `docs/demo-script.md` com as contas deste documento (obra `QA1`). O resultado esperado é o descrito lá; aqui basta registrar:

| # | Passo | OK | Obs. |
|---|---|---|---|
| N1 🔴 | Criar obra → equipes → WIP → enviar → aprovar `C01` → apontamento → nova versão `C02` → pacote → autorizar → aceitar `P01` → arquivar → relatório final | [ ] | |
| N2 | Tempo total e pontos de atrito anotados | [ ] | |

---

## Limitações conhecidas (não são defeitos novos)

Não abra apontamento para estes itens; estão no `CHANGELOG.md` e no `PROGRESS.md` como adiados:

- sem notificações nem widget de Dashboard para o plano de entregas; sem alertas de retenção;
- sem vínculo BCF automático na rejeição de revisão;
- sem comando `occ` para abortar um pedido preso em `approving`/`accepting`;
- listas sem paginação; adequação não atualizada na publicação; sem aviso de nomenclatura ao salvar no WIP; sem coluna de estado na lista do Files;
- obra encerrada não pode ser reaberta;
- comparação com a revisão anterior e IDS não implementados; datas seriais do Excel podem exigir texto `AAAA-MM-DD`;
- auditoria: sem reselagem após troca do segredo e sem comando para registros sem selo; a ponta da cadeia não é autenticada;
- integridade: cópias arquivadas antigas só têm a existência conferida; sem comando para aceitar um órfão legítimo.

## Como relatar um defeito

Inclua: bloco e número do teste (ex.: `E9`), versão do app e do Nextcloud, conta e idioma, passos, resultado esperado × obtido, captura de tela, trecho do `nextcloud.log` (sem dados pessoais) e o horário. Em repositório público, **nunca** anexe dados reais; troque nomes, e-mails e códigos por fictícios.

## Modelo do relatório de execução

```
# QA manual — <AAAA-MM-DD>
Versão do app: 0.5.1-beta.1 · Nextcloud: 35.0.x · PHP: x.y · Banco: ...
Navegadores/clientes: ...
Executor: <iniciais> (sem nome completo)

| Bloco | Testes | OK | Falhas | Bloqueios (🔴) |
|---|---|---|---|---|
| A | 14 | | | |
| ... |

Falhas: <id> — resumo — apontamento <link>
Decisão: [ ] aprovado  [ ] aprovado com ressalvas  [ ] reprovado
```
