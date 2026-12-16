# Lista de QA manual do aplicativo instalado (v0.5.1-beta.1)

Roteiro para quem recebe o pacote `bimcde-<versão>.tar.gz` e quer **conferir à mão** se o CDE BIM funciona numa instância Nextcloud 35 já instalada. Complementa os testes automáticos (unit, servidor, e2e): aqui se testa o que só um humano percebe, como texto cortado, mensagem confusa, fluxo estranho e comportamento nos clientes reais.

**Como usar**

- Um teste por linha. Marque `[x]` quando o resultado esperado ocorrer; senão anote em **Obs.** (o que aconteceu, captura de tela, hora) e abra um apontamento no repositório.
- A coluna **Quem** é o papel da conta que executa o passo. Troque de conta (janela anônima ou outro navegador) a cada mudança.
- Os blocos são independentes, mas **A → B → C** devem ser feitos na ordem (instalação, contas, obra). Os demais usam a obra `QA1` criada em C. Os blocos **O a S** (legado, reativação, retenção, concorrência, varredura `occ`) vêm depois do N e também usam as contas e a obra deste roteiro.
- Os passos com sufixo de letra (`A15`, `C5b`, `F11`…) foram acrescentados depois da v0.5.1-beta.1 sem renumerar os antigos, para não quebrar relatórios já iniciados.
- Use só dados fictícios: obra `QA1` / "Obra Exemplo QA", e-mails `@example.test`, arquivos de `tests/fixtures/` (IFC e PDF pequenos) ou arquivos sem valor. **Nunca** use dados reais de clientes, obras ou pessoas, nem coloque o texto de normas no sistema.
- Sinalização: 🔴 bloqueia a release · 🟠 grave, corrigir logo · 🟡 incômodo · ⚪ cosmético. Sem ícone = 🟠.
- Registre o resultado em `docs/test-reports/qa-manual-<AAAA-MM-DD>.md` (modelo no fim) **fora de commits que tragam dados reais**.
- Os comandos usam `sudo -u www-data php /var/www/nextcloud/occ`; abreviados aqui como `occ`. Ajuste caminho e usuário ao servidor. **Nunca** rode `occ` como `root` (cria arquivos que o servidor web não consegue ler; ver A20).

**Ordem sugerida quando o tempo é curto (prioridade)**

| Prioridade | Itens | Por quê |
|---|---|---|
| **P0** — antes de colocar dados reais | A15–A18 (PHP 8.5, ARM64, JIT, reinício do FPM), A1–A3, A6, B1–B2, P1–P5 e P2b (desativar/reativar; trava da conta `cde` com o app desativado), C5b–C5c, E7, F11–F15, F19, B8 + backup restaurável | travamento em série já visto na produção; app desativado sem aviso perde a máscara; papéis acumulados e acesso entre obras são o coração da segurança |
| **P1** — primeira semana de uso | restante de A–J (inclui G13 se uma pessoa acumula papéis), O1–O6 e O9 (se há obra legada), Q1–Q6 (retenção e cron), R1–R4, S1 | fluxo completo, legado, lixeira e concorrência |
| **P2** — antes da próxima versão | K, L, M, N, O7+, Q7+, R5+ | viewer, notificações, acessibilidade, extremos |

**Ambiente de referência**

| Item | Valor |
|---|---|
| Nextcloud | 35.0.x, PHP 8.3–8.5, banco real (PostgreSQL recomendado) |
| Plataforma | Anotar a arquitetura (`uname -m`: x86_64 ou aarch64/ARM64), a versão exata do PHP (`php -v`), se o PHP roda como FPM e o nome do serviço (`php8.5-fpm`), e o estado do OPcache/JIT (A15). Nenhuma extensão nativa é exigida pelo app, mas o PHP 8.5 e o ARM64 só têm CI parcial (P.3) |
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
| `qa_duplo` | pt_BR | **Administrador do CDE** e **Líder da equipe ELE** ao mesmo tempo (papéis acumulados; C5b) |
| `qa_multi` | en | Líder da equipe ARQ **e** Membro da equipe ELE (duas equipes; C5e) |
| `qa_dono` | pt_BR | Dono de uma pasta legada compartilhada, usada só no bloco O |

Na **produção** de uma pessoa só, quem executa costuma ser o administrador do Nextcloud e também o Administrador do CDE. Use contas `qa_*` para os demais papéis e **desative-as ao fim** (`occ user:disable`), em vez de apagar, para preservar a auditoria. Ver o aviso de produção no fim do bloco P.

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
| A8 | Configurar `project_creators` e a retenção `90, 365` (guia, seção 4) | Setup checks de retenção ficam verdes. *(Repete A6c/A6d por outro caminho: se já fez A6c, só confira o resultado.)* | admin do servidor | [ ] | |
| A9 | Abrir `occ list \| grep bimcde` | Comandos `bimcde:*` listados e com `--help` em pt_BR e en conforme o locale | admin do servidor | [ ] | |
| A10 | Modo de tarefas: confirmar "Cron" e rodar `occ background-job:list \| grep -i bimcde` | Cinco jobs periódicos listados: `RevokeProtectedTokensJob` (1 h), `FragmentsCleanupJob` (7 dias), `DueDatesJob` (6 h), `ReviewRecoveryJob` (10 min), `IntegrityJob` (24 h). `ReviewJob`, `PackageJob` e `RestoreTrashItemJob` **só aparecem enquanto há trabalho enfileirado** (não é defeito se faltarem) | admin do servidor | [ ] | |
| A11 🔴 | **Atualização:** em instância com versão anterior e obra de teste, seguir a seção 5 do guia (modo de manutenção, trocar a pasta, `occ upgrade`) | Sem erro; a obra de teste e seus arquivos continuam; a aba CDE continua funcionando | admin do servidor | [ ] | |
| A12 | Após A11, **reiniciar o PHP-FPM** (e o servidor web, se usa cache de rotas) e abrir `/apps/bimcde/` | Rotas novas funcionam (sem 404 nem página em branco); nenhum worker morto no log do FPM (ver A16) | `qa_gestor` | [ ] | |
| A13 | `occ app:disable bimcde` e abrir os arquivos da obra no Arquivos | Arquivos e compartilhamentos continuam acessíveis; nada foi apagado. Reativar com `app:enable` | admin do servidor | [ ] | |
| A14 | Tentar `occ app:remove bimcde` **somente numa cópia descartável** | As 24 tabelas `oc_bimcde_*`, pastas, grupos `bimcde-*`, etiquetas e chaves `appconfig` **continuam**, como diz o guia (seção 6); conferir com `\dt oc_bimcde_*` (o prefixo segue o `dbtableprefix` do `config.php`) e anotar qualquer divergência da lista do guia. No NC 35 o `app:remove` sem `--keep-data` desativa o app e roda os passos de desinstalação; o CDE BIM não tem passo de desinstalação, então o resultado deve ser igual com e sem `--keep-data` (testar os dois) | admin do servidor | [ ] | |
| A15 🔴 | Antes de instalar, registrar a plataforma: `uname -m`, `php -v`, `php -m \| grep -i -E "opcache\|apcu"`, e as diretivas `opcache.enable`, `opcache.jit`, `opcache.jit_buffer_size`, `opcache.validate_timestamps` **do FPM** (página `phpinfo()` temporária numa instância descartável, ou `php-fpm8.5 -i`) e **do CLI** | Valores anotados no relatório (PHP 8.5.x, aarch64, JIT ligado ou não). O CLI e o FPM podem ter `php.ini` diferentes; o que importa para o app é o do FPM. **Sinais de risco:** `opcache.jit` diferente de `disable`/`off` com `opcache.jit_buffer_size` > 0 (JIT ligado: no PHP 8.4+ o padrão é desligado, então alguém o ligou; é o principal suspeito dos SIGSEGV vistos em produção ARM64) e `opcache.validate_timestamps=0` (o OPcache nunca relê arquivos trocados: sem reiniciar o FPM, código antigo e novo convivem) | admin do servidor | [ ] | |
| A16 🔴 | **Instalação manual do tarball com PHP-FPM**, na ordem: `occ maintenance:mode --on`; extrair e `chown` (A2); **`sudo systemctl restart php8.5-fpm`** (confira o nome com `systemctl list-units \| grep fpm`); `occ app:enable bimcde`; `occ maintenance:mode --off`. Depois: `sudo journalctl -u php8.5-fpm --since "15 min ago" \| grep -i -E "SIGSEGV\|exited on signal"`, o log próprio do FPM (`/var/log/php8.5-fpm.log`, linhas `child … exited on signal 11`) e `sudo dmesg \| grep -i segfault` | Nenhum worker morto por sinal; a ativação termina sem erro. O `app:enable` é comando do núcleo e funciona com o modo de manutenção ligado, mas os comandos `bimcde:*` **não existem** enquanto ele estiver ligado (o `occ` não carrega comandos de apps nesse modo): rode `bimcde:setup` e afins só depois do `--off`. **Esta ordem ainda não está no guia (pendência P.3):** se funcionar, é a evidência para documentá-la; se SIGSEGV voltar, ir para A16b | admin do servidor | [ ] | |
| A16b 🔴 | **Se SIGSEGV voltar, ou se A15 mostrou JIT ligado:** (1) desligar o JIT **no FPM** (`opcache.jit=disable` no `php.ini`/`conf.d` do FPM), reiniciar o FPM e repetir A16; este passo é reversível e pode ser feito na produção, porque o Nextcloud não depende do JIT; (2) só em descartável: reproduzir copiando os arquivos **sem** reiniciar o FPM e ativando, com JIT ligado e depois desligado; (3) com `coredumpctl` instalado, `coredumpctl gdb php-fpm8.5` e `bt full` do primeiro dump; (4) repetir com PHP 8.4 se possível | Conclusão registrada: causa (JIT no ARM64, cópia com FPM rodando, bug do PHP 8.5 ou outra) e contorno. Se o JIT desligado resolve, registrar na P.3 como recomendação do guia. Anexar o backtrace **sem caminhos nem nomes reais** ao apontamento | admin do servidor | [ ] | |
| A17 | Conferir a versão ativa: `occ app:list \| grep -A0 bimcde` e **Aplicativos › Seus aplicativos** | `bimcde: 0.5.1-beta.1` (ou a versão testada), igual ao nome do pacote; `occ integrity:check-app bimcde` anotado (o pacote ainda não é assinado pela loja: não bloquear a release por isso, só registrar) | admin do servidor | [ ] | |
| A18 🔴 | Teste de fumaça de 10 minutos após ativar: abrir todas as abas da obra, o viewer IFC e o PDF, enviar e aprovar um arquivo (E1/E9), com `tail -f /var/www/nextcloud/data/nextcloud.log \| grep -i bimcde` (ajuste o caminho do `datadirectory`) e o log do FPM abertos | Sem exceções PHP, sem `Allowed memory size`, sem worker morto; anotar qualquer `Deprecated` do PHP 8.5 vindo de `custom_apps/bimcde` (aviso de compatibilidade futura) | admin do servidor | [ ] | |
| A19 | Instalação pela **loja** de aplicativos (quando a versão beta estiver listada): canal beta ligado em Administração, `occ app:install bimcde` (ou pela interface) numa instância descartável | Instala sem copiar à mão; mesma conta de serviço e mesmos avisos de A3–A6. Se o servidor **não achar** o app (já ocorreu), anotar o `app_install_overwrite`, o canal (`appstoreenabled`, `appstore_experimental_apps_enabled`) e a versão do NC; o tarball segue como plano B | admin do servidor | [ ] | |
| A20 | Dono dos arquivos: `find /var/www/nextcloud/custom_apps/bimcde ! -user www-data` e `find <datadirectory> ! -user www-data -maxdepth 2` | Saídas vazias (nenhum arquivo de `root`); se houver, o `occ` foi rodado sem `-u www-data` | admin do servidor | [ ] | |
| A21 🟡 | **Reversão (descartável):** restaurar a pasta de uma versão **anterior** do app sobre um banco já migrado para a posterior e rodar `occ app:enable bimcde` | Recusa clara ou comportamento seguro; documentar que o caminho de volta é o **backup** (banco + pasta + dados), não "trocar a pasta" | admin do servidor | [ ] | |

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
| B9 | Conta `cde` **que já existia com arquivos** (cenário de produção com migração prévia): `occ bimcde:setup` sem opções, depois `occ user:info cde` e `occ bimcde:setup --adopt-account` só em cópia descartável | Sem opções: só mostra a situação, não altera. `--adopt-account` remove a senha e bloqueia o login (**anotar** o aviso e se pede confirmação). Com P.2: numa instalação **nova** com `cde` de outra pessoa, a ativação cria e usa `cde-bim` (aviso no terminal) e a tela oferece **Usar "cde" no lugar**; conferir que a senha de `cde` continua valendo até essa escolha, e que depois de criar uma obra a troca é recusada (409) | admin do servidor | [ ] | |
| B10 🟠 | Em instância descartável, `occ user:disable cde` e abrir a obra com `qa_arq` e `qa_gestor` | Anotar o efeito (arquivos acessíveis? shares continuam? setup check acusa?). Reativar com `occ user:enable cde` e conferir que tudo volta | admin do servidor | [ ] | |
| B11 🟡 | Quota: em descartável, `occ user:setting cde files quota 50MB` e tentar aprovar (E9) um arquivo maior que o espaço restante | Falha **limpa**: mensagem compreensível, nenhum arquivo parcial em `_STAGING` ou `01_COMPARTILHADO`, pedido volta ao estado anterior ou fica em estado retomável; `occ bimcde:consistency:check` sem divergência. Restaurar a quota (`default`) | `qa_arq_lider` | [ ] | |

## C. Obras, equipes, membros e permissões

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| C1 | Abrir **CDE BIM** no menu de apps | Lista de obras vazia, texto de estado vazio, tudo em pt_BR | `qa_gestor` | [ ] | |
| C2 | Abrir o mesmo endereço com `qa_externo` | Página abre, mas **sem** botão "Nova obra" e sem obras | `qa_externo` | [ ] | |
| C3 🔴 | **Nova obra** (assistente de 5 passos): código `QA1`, nome "Obra Exemplo QA", template ISO pt_BR, equipes ARQ/EST/ELE/HID, **mais** uma equipe extra `MEC` | Cada passo valida (código com minúscula ou 1 letra é recusado com mensagem); no fim a obra aparece na lista com o papel "Administrador do CDE" | `qa_gestor` | [ ] | |
| C4 | Criar de novo `QA1` | Erro claro "código já existe"; nada duplicado (conferir grupos e pastas) | `qa_gestor` | [ ] | |
| C5 🔴 | Em **Membros**, adicionar todas as contas da tabela acima nos papéis indicados | Cada uma aparece na tabela; contas de equipe exigem equipe; papel sem equipe com equipe escolhida é recusado | `qa_gestor` | [ ] | |
| C5b 🔴 | **Papéis acumulados:** adicionar `qa_duplo` como **Administrador do CDE** e também como **Líder da equipe ELE**; conferir **Membros**, `occ bimcde:member:list QA1` e **CDE BIM › lista de obras** (campo de papéis) | Duas participações distintas (uma sem equipe, outra com `ELE`); a lista de obras mostra os **dois** papéis, ou anotar qual aparece; remover só uma delas (C8) mantém a outra | `qa_gestor`, `qa_duplo` | [ ] | |
| C5b2 🔴 | Com `qa_duplo`: abrir Arquivos, a aba **Permissões** e o simulador nos caminhos do WIP da ELE, do WIP da ARQ e da área Compartilhado | Acesso = **união** dos papéis: edita o WIP da ELE; gestão (00 e 04) com escrita; **sem** WIP da ARQ (o papel de administrador não dá WIP de outra equipe). Anotar qualquer permissão maior do que a soma esperada | `qa_duplo` | [ ] | |
| C5b3 🔴 | Com `qa_duplo`: aprovar um envio da **ELE** feito por `qa_ele`; tentar aprovar um envio da **ARQ**; tentar aprovar um envio **dele mesmo** (como membro da ELE, com autoaprovação desligada) | ELE (outro autor): aprova. ARQ: recusado (ser Administrador do CDE **não** aprova por outra equipe). Próprio envio: recusado e o texto explica. Nenhum caminho "mistura" os papéis | `qa_duplo` | [ ] | |
| C5c 🟠 | **O gestor se adiciona como membro:** em **Membros › Adicionar membro**, logado como `qa_gestor`, (a) digitar `qa_gestor`, depois parte do nome de exibição; (b) clicar em **Adicionar a mim mesmo**; escolher papel Membro de equipe e equipe ARQ e adicionar; repetir com `qa_duplo` | (a) A própria conta aparece no topo da lista com a linha "Você (qa_gestor)", mesmo que a busca do núcleo não a traga (o `UserPlugin` do NC 35 sempre tira o usuário atual dos resultados, `unset($users[$currentUser->getUID()])` em `lib/private/Collaboration/Collaborators/UserPlugin.php`); (b) o botão preenche a própria conta. A participação é criada e o gestor passa a ver o WIP da ARQ. O e-mail da própria conta não é usado na busca local (só id e nome). Contas **desabilitadas** continuam fora do seletor (filtro do núcleo); para elas, `occ bimcde:member:add` | `qa_gestor` | [ ] | |
| C5d 🟠 | **Restrições de descoberta de contas** (Administração › Compartilhamento): (a) desligar "Permitir autocompletar nomes de usuário"; (b) "Restringir à correspondência exata"; (c) "Só compartilhar com membros dos próprios grupos" (a recomendação R-10 do plano) | (a)/(b): o seletor só acha por uid/e-mail exatos; anotar o texto de "nenhum resultado". (c): `qa_gestor` só vê contas que dividem grupo com ele, **inclusive não vê `qa_coord` de outra empresa**; anotar o que o guia deve dizer (adicionar por `occ` ou criar um grupo comum). Restaurar as opções | `qa_admin`, `qa_gestor` | [ ] | |
| C5e 🟠 | `qa_multi`: Líder da ARQ **e** Membro da ELE. Enviar um arquivo da ELE e tentar aprovar; depois enviar da ARQ com outro autor e aprovar | Na ELE ele envia/edita, mas **não** aprova (é líder só da ARQ); na ARQ aprova. Em Revisões, a fila mostra só o que ele pode decidir | `qa_multi` | [ ] | |
| C5f 🟡 | Mesma pessoa por **dois caminhos**: `qa_arq` direto como Membro da ARQ **e** por um grupo do NC como Leitor; encerrar só a participação direta | Fica com o Leitor do grupo; Arquivos reflete a mudança sem sair e entrar de novo (clientes de sync: no próximo ciclo) | `qa_gestor`, `qa_arq` | [ ] | |
| C5g 🟠 | **Último administrador:** com uma obra descartável que tem **um** Administrador do CDE, (a) na interface, conferir o botão **Encerrar participação** dele; (b) pela rota OCS (`fetch` como em C7b, com `reason`); (c) `occ bimcde:member:remove QA1 <conta> --role=admin --reason=teste`; (d) adicionar um segundo administrador e repetir; (e) com o segundo administrador **desabilitado** no NC, repetir | (a) Botão desabilitado, com o aviso "Este é o último administrador da obra…" abaixo da tabela; (b) **409** com a mesma mensagem; (c) saída 1 com a mesma mensagem; (d) o encerramento passa (um administrador sai, o outro fica); (e) recusado: conta desabilitada, excluída ou grupo sem contas ativas não conta como administrador restante. A exclusão da conta no NC continua encerrando a participação sozinha (a conta não existe mais), e aí a obra pode ficar sem administrador: recuperar com `occ bimcde:member:add QA1 <conta> admin` | `qa_gestor` | [ ] | |
| C5h | **Administrador do Nextcloud sem papel na obra** (`qa_admin` ainda não é membro): abrir `/apps/bimcde/`, a obra `QA1` e os arquivos | Ser administrador do NC **não dá** papel em obra alguma (ver `docs/permissions.md`): não lista a obra, não abre abas e não decide nada; usa `occ`. **Exceção:** o administrador do NC sempre pode **criar** obras, mesmo fora de "Quem pode criar obras" (`ProjectCreators`), e vira Administrador do CDE da obra que criar. Anotar mensagens | `qa_admin` | [ ] | |
| C5i | Participante com **conta desabilitada** (`occ user:disable qa_arq`) ou **excluída** (descartável): abrir Membros, Auditoria, linha do tempo de um arquivo dela e o relatório de participação; tentar adicionar a conta desabilitada pelo seletor | Nenhum erro 500; aparece o uid ou "usuário removido" (R-19); a participação continua no histórico; `occ user:enable` devolve o acesso. A conta desabilitada **não aparece** no seletor (filtro do núcleo, ver C5c): não é defeito do app | `qa_gestor` | [ ] | |
| C6 | Adicionar um **grupo** do Nextcloud como membro | Os integrantes do grupo ganham acesso; remover um deles do grupo tira o acesso na requisição seguinte (o app ressincroniza na hora, `GroupMembershipListener`) | `qa_gestor` | [ ] | |
| C7 | Encerrar a participação de um membro **sem motivo** | Recusado: o motivo é obrigatório *(na interface: o botão fica desabilitado)* | `qa_gestor` | [ ] | |
| C7b 🟡 | Mesma ação **sem passar pela interface**. A rota é **OCS**: no console do navegador, `fetch('/ocs/v2.php/apps/bimcde/api/v1/projects/<id>/members/<memberId>', {method: 'DELETE', headers: {'OCS-APIRequest': 'true', Accept: 'application/json'}})`, sem `reason` e com `reason` só de espaços, numa participação de teste. Repetir com `occ bimcde:member:remove QA1 <conta>` sem `--reason` | Rota: **400** "Informe o motivo do encerramento da participação."; `occ`: saída 1 pedindo `--reason`. Nada encerrado e nada na auditoria. Com motivo, 200 e `member.ended` com o motivo | `qa_gestor` | [ ] | |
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
| D10 | Excluir um arquivo do WIP da ARQ | Vai para a lixeira; o líder o restaura na **Lixeira da obra** (a restauração é um job: precisa de cron) | `qa_arq`, `qa_arq_lider` | [ ] | |
| D11 | Aba **CDE** na sidebar de um arquivo do WIP | Mostra obra, área "Em andamento – ARQ", equipe e papel | `qa_arq` | [ ] | |
| D12 | Aba **CDE** num arquivo pessoal fora de obra | Estado vazio "Fora de obra CDE", sem erro no console | `qa_externo` | [ ] | |
| D13 🟡 | Renomear/mover no cliente desktop o ponto de montagem `QA1 – Em andamento – ARQ`, depois `occ bimcde:repair QA1 --dry-run` e `--fix-mounts` | Dry-run lista a divergência sem alterar; `--fix-mounts` devolve ao lugar padrão (R-07) e audita | `qa_arq`, admin do servidor | [ ] | |
| D14 🟡 | Mover (no cliente ou na web) um arquivo do WIP da ARQ para **fora** do WIP (para a pasta pessoal) e do WIP para a área Compartilhado | **Limitação conhecida:** o veto de mover para fora do WIP foi adiado (etapa 1.10). Anotar o que ocorre: a área Compartilhado deve continuar somente leitura (D8); o arquivo movido deixa de ser protegido pelo fluxo | `qa_arq` | [ ] | |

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
| E20 🟠 | **Autoaprovação ligada:** em **Revisões**, o `qa_gestor` liga "permitir autoaprovação"; `qa_arq_lider` envia e aprova o próprio envio; depois desliga e repete | Ligada: aprova e a auditoria tem `review.self_approved`; desligada: volta a recusar (E7). A mudança fica em `workflow.settings_changed` | `qa_gestor`, `qa_arq_lider` | [ ] | |
| E21 🟡 | Após enviar para revisão, **apagar** o arquivo do WIP (lixeira) e depois aprovar | A revisão usa a cópia congelada: aprova com o conteúdo enviado; o arquivo apagado continua restaurável pela lixeira da obra | `qa_arq`, `qa_arq_lider` | [ ] | |
| E22 🟡 | Pedido preso: simular cron parado com o arquivo grande de E17 em "Compartilhando…", religar o cron | `ReviewRecoveryJob` retoma sem duplicar `C0n`. **Limitação conhecida:** não há `occ` para abortar um pedido preso; anotar o tempo de recuperação | `qa_arq_lider`, admin do servidor | [ ] | |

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
| F8 | Obra sensível. Numa obra ISO **ninguém** consegue compartilhar (os shares do WIP não têm o bit de compartilhar e `allow_reshare` é sempre falso), então o teste só é significativo no **legado**: `occ bimcde:project:sensitive LEG1 --enable` (bloco O) e o **dono** `qa_dono` tenta criar link público, compartilhar por e-mail e com conta federada de um arquivo da obra; depois compartilhar com `qa_ele` (conta interna) | Link, e-mail e federação recusados com mensagem; compartilhar com conta ou grupo do próprio servidor continua permitido. Na obra ISO `QA1`, só conferir que o botão de compartilhar não oferece link (F17) | `qa_dono` | [ ] | |
| F9 | Encerrar a sessão em outra aba e tentar uma ação | Pede login; sem erro cru na tela (CSRF/sessão expirada tratada) | qualquer | [ ] | |
| F10 | Tentar compartilhar a pasta da obra (ou um arquivo dela) com um usuário de fora pela interface do Arquivos | Esperado: a interface não deixa compartilhar (os shares criados pelo app não dão o bit de compartilhar; o WIP é `ler, alterar, criar, excluir` e as áreas são só leitura), e o servidor recusa por OCS (`POST /ocs/v2.php/apps/files_sharing/api/v1/shares`). Conferir com `occ bimcde:access:check qa_externo QA1 <caminho>` que `qa_externo` segue sem acesso | `qa_arq` | [ ] | |
| F11 🔴 | **Acesso entre obras por id** (IDOR): `qa_ele` é de `QA1`, não de `QA2`. No console, `fetch` (com `OCS-APIRequest: true`) das rotas `/ocs/v2.php/apps/bimcde/api/v1/projects/<id QA2>/members`, `/teams`, `/audit`, `/trash`, `/permissions`, `/access`; e as rotas **fora do OCS** (`/index.php/apps/bimcde/api/v1/projects/<id QA2>/reviews`, `/containers`, `/packages`, `/audit/verify`, apontamentos), essas com o cabeçalho `requesttoken: OC.requestToken` | Obra inexistente e obra sem participação dão o **mesmo** 403 com a mesma mensagem, sem código nem nome da obra (`docs/api.md`, "Não vazamento"); nenhum dado de `QA2`. Os ids são sequenciais: testar também ids inexistentes e, dentro de `QA1`, ids de participação/pedido de **outra** obra (404) | `qa_ele` | [ ] | |
| F12 🔴 | **Matriz de papel × rota de escrita:** com cada conta (`qa_leitor`, `qa_arq`, `qa_ele_lider`, `qa_contrat`, `qa_externo`) tentar pelo console: criar equipe, adicionar/encerrar membro, `PUT /rules` (obra ISO dá erro; só legada), aprovar, autorizar pacote, arquivar, encerrar a obra, importar BCF e metadados | Cada chamada **fora do papel** recebe 403 (não participante) ou 404 (item de outra obra); nenhuma altera dados; a auditoria não registra sucesso. Registrar a tabela resultante no relatório | cada conta | [ ] | |
| F13 🟠 | **Autenticação das rotas OCS e das rotas só de sessão:** `curl -u qa_arq:<senha de aplicativo> -H 'OCS-APIRequest: true' -H 'Accept: application/json' https://<servidor>/ocs/v2.php/apps/bimcde/api/v1/projects`; sem o cabeçalho; e a mesma conta contra as rotas só de sessão (ex.: `/apps/bimcde/api/v1/...` de apontamentos/BCF, viewer) | As rotas OCS **aceitam** senha de aplicativo (comportamento do Nextcloud, documentado em `docs/api.md`) e devolvem só as obras daquela conta, com as **mesmas** regras de papel; sem `OCS-APIRequest` dá 412. **Correção da expectativa:** as rotas "só de sessão" (`/index.php/apps/bimcde/api/v1/…`, BCF, viewer) também atendem Basic auth com senha de aplicativo **quando o pedido traz `OCS-APIRequest: true`**, porque o núcleo trata esse cabeçalho como prova anti-CSRF (`Request::passesCSRFCheck`, NC 35). Sem o cabeçalho e sem `requesttoken`: 412. Não é falha de segurança (as regras de papel continuam valendo) e está documentado em `docs/api.md` ("Autenticação") e em `docs/security.md`. Rota de escrita que aceite Basic sem checar o papel é 🔴. As rotas de `SetupController` seguem só para administradores do NC. Revogar a senha de aplicativo corta o acesso na hora | `qa_arq` | [ ] | |
| F14 🔴 | **WebDAV direto**, com senha de aplicativo (`curl`): `PUT` e `DELETE` no WIP da ELE (como `qa_arq`); `PUT`, `MOVE`, `COPY` **para dentro** de `01_COMPARTILHADO` e `02_PUBLICADO`; `PROPFIND` e `GET` em `CDE/` como `qa_externo`; `PUT` na obra encerrada | Tudo fora do papel dá 403/404 e **nada muda** (conferir o hash e a lista de arquivos antes e depois). `PROPFIND` do externo não revela nomes de obra | `qa_arq`, `qa_externo` | [ ] | |
| F15 🔴 | **Quem enxerga o quê nas pastas internas** (`_STAGING`, `00_GESTAO`, `03_ARQUIVADO`, `04_REFERENCIA`, `RESTRITO`) pelo Arquivos e pelo WebDAV | Conforme `docs/permissions.md`: leitor só `Publicado`; membro de outra equipe não vê o WIP alheio nem o `_STAGING`; `_STAGING` e `03_ARQUIVADO` sem escrita para membros. Anotar qualquer pasta visível além do esperado | cada conta | [ ] | |
| F16 | **Sessão e conta:** com `qa_arq` logado, `occ user:disable qa_arq` e tentar uma ação na aba e uma sincronização no cliente; depois trocar a senha de `qa_arq` e testar de novo | Próxima ação pede login/falha com mensagem; o cliente de sync deixa de sincronizar; nada vaza em cache | `qa_arq`, admin do servidor | [ ] | |
| F17 🟡 | **Link público** de um arquivo do WIP numa obra **não** sensível (F8 cobre a sensível), e link de pasta na `01_COMPARTILHADO` | Esperado: **impossível** nas obras ISO (sem o bit de compartilhar; ver F10), também pelo OCS `files_sharing` com `shareType=3`. Se algum link for criado, é 🔴 (R-20: "nunca links públicos para WIP") | `qa_arq` | [ ] | |
| F18 🟠 | **Encoding e tamanho:** nomes com `\`, `:`, `*`, nomes reservados do Windows (`CON`, `NUL`), nome terminado em ponto/espaço, caminho > 4000 caracteres, arquivo de 0 byte, arquivo sem extensão no fluxo de revisão | Sem erro 500; mensagens claras; o cliente desktop não fica em laço de erro (D7) | `qa_arq` | [ ] | |
| F19 🔴 | **Grupo gerenciado alterado à mão com o app ativo:** `occ group:adduser bimcde-<id>-eq-ELE qa_externo` (o id está em `occ group:list \| grep bimcde`); `qa_externo` abre o WIP da ELE; ver a auditoria; `occ bimcde:consistency:check QA1`; `occ bimcde:repair QA1` | **Comportamento atual (código):** o `GroupMembershipListener` só **audita** (`group.external_change`) e não desfaz; `qa_externo` ganha o acesso do grupo até o próximo `repair` ou a próxima mudança de participação na obra. O `consistency:check` acusa "Remove from group" e o `repair` o retira. Anotar quanto tempo o acesso indevido durou e se algum aviso chegou ao administrador (hoje nenhum). Abrir apontamento se a expectativa for desfazer na hora | admin do servidor, `qa_externo` | [ ] | |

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
| G13 🟠 | **Papéis acumulados na decisão B** (cenário da produção de uma pessoa só): dar a `qa_duplo` também os papéis `lead` e `appointing` (`occ bimcde:member:add QA1 qa_duplo lead` e `… appointing`); ele cria, envia, **autoriza** e **aceita** o próprio pacote | Permitido por desenho (`docs/packages.md`, "Separação de funções"), com `package.self_authorized` e `package.self_accepted` na auditoria e no relatório PDF do pacote. Anotar se a interface avisa que a mesma pessoa está decidindo as duas etapas (hoje não avisa) | `qa_duplo` | [ ] | |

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
| J11 🔴 | **Rota que a trava não bloqueia (R-01):** **só em descartável** e com snapshot antes, `occ files:transfer-ownership --path=CDE/QA1/Obra/02_PUBLICADO cde qa_admin` (sem `--path` a transferência leva **todas** as obras); depois `occ bimcde:integrity:verify QA1 --full` e `occ bimcde:consistency:check QA1` | A transferência não é bloqueada (os dados são movidos, não apagados), mas a verificação **acusa** os arquivos que saíram da conta de serviço e o reparo acusa a pasta e o share faltando. **Não dá para desfazer com outro `transfer-ownership`:** o núcleo grava em `transferred from cde on <data>/` no destino, não no caminho original. Voltar ao snapshot; anotar o que o `repair` faria (recriaria a pasta vazia) | admin do servidor | [ ] | |
| J12 | Backup e **restauração real** em instância descartável: dump do banco + pasta de dados juntos, restaurar, `occ maintenance:data-fingerprint`, depois `occ bimcde:audit:verify`, `integrity:verify --full`, `consistency:check` | Tudo verde ou divergências explicáveis; cliente desktop pede ressincronização. Preencher o relatório de backup de B8 só **depois** deste teste | admin do servidor | [ ] | |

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
| K20 | IFC grande (~100 MB; para ~200 MB use `dev/tools/gen-large-ifc.py`, arquivo fictício) | Abre, com aviso de tempo/memória; aba não trava. **Registrar**: tamanho, tempo da 1ª e da 2ª abertura, memória da aba (gerenciador de tarefas do navegador), erros de CSP/WASM | `qa_arq` | [ ] | |
| K20b | Cache de fragments: depois de abrir 2 ou 3 IFC, conferir o tamanho de `appdata_<instanceid>/bimcde/fragments` e rodar `occ background-job:execute <id>` do `FragmentsCleanupJob` (id em `background-job:list`) | Cache dentro dos tetos (512 MB por modelo, 2 GB por usuário, 4 GB compartilhado); a limpeza remove só o que expirou; cache de quem **não** tem escrita fica no escopo do usuário, não no compartilhado (R-12) | admin do servidor | [ ] | |
| K20c | IFC corrompido/truncado e IFC de outro esquema (IFC2X3, IFC4X3) | Mensagem de erro compreensível; a aba continua utilizável; o envio para revisão (E8) mostra a verificação de esquema sem erro 500 | `qa_arq` | [ ] | |
| K20d | Dois usuários abrem o **mesmo** IFC grande ao mesmo tempo (1ª vez, sem cache) | Os dois renderizam; só um cache é gravado; sem erro de lock nem arquivo de cache truncado | `qa_arq`, `qa_ele_lider` | [ ] | |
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
| L9 | **Fila de notificações e e-mail** com SMTP de teste desligado/lento | O fluxo de revisão **não** falha nem atrasa por causa do e-mail; erro de envio vai ao log sem dados pessoais; a notificação do sino sai mesmo assim | `qa_arq_lider` | [ ] | |
| L10 | **Conta sem e-mail** e conta com idioma que não é pt_BR/en (ex.: `es`) como destinatárias | Sem erro; idioma cai no padrão; a notificação do sino aparece | `qa_gestor` | [ ] | |
| L11 🟡 | **Eventos de ciclo de vida do app** (hoje sem aviso próprio): desativar e reativar o app (P2) | Auditoria `app.disabled`/`app.reenabled`/`app.reconciled` e notificação "O CDE BIM ficou desativado…" aos administradores do Nextcloud depois da reconciliação (ver bloco P) | admin do servidor | [ ] | |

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


## O. Obras legadas e máscara de permissões

Só para quem tem (ou terá) pastas já compartilhadas com edição para todos. Use uma pasta **fictícia** de `qa_dono`, com subpastas `ARQ` e `ELE`, compartilhada com `qa_arq`, `qa_ele` e `qa_leitor` com edição. Referência: `docs/permissions.md`, ADR-001, ADR-004, runbook.

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| O1 🔴 | `occ bimcde:project:import-legacy qa_dono "Obras/Legado QA" LEG1 --dry-run`, depois sem `--dry-run` | Dry-run mostra o mapa de equipes e não grava; a importação **não cria pastas, grupos nem shares** e não altera o compartilhamento; pasta dentro de outra obra, com `..` ou código em uso é recusada | admin do servidor | [ ] | |
| O2 🔴 | **Antes** de ligar a máscara, `qa_leitor` edita um arquivo da pasta legada | Edita (o share dá edição): **é o estado de risco** do legado; anotar | `qa_leitor` | [ ] | |
| O3 🔴 | `occ bimcde:project:mask LEG1 --enable`, adicionar membros (`member:add`), repetir O2 e testar `qa_arq` na pasta `ARQ` e na `ELE`, `qa_ele` ao contrário, `qa_dono` | Leitor: só leitura. Membro da ARQ: edita só `ARQ`. Sem participação: só leitura. **O dono nunca é mascarado.** Pastas das equipes não podem ser renomeadas/excluídas. A regra vale na requisição seguinte | cada conta | [ ] | |
| O4 | `occ bimcde:access:check qa_arq LEG1 ARQ` e `occ bimcde:acl:list LEG1` | Resposta coerente com o que a interface fez em O3; `acl:set` cria/remove regra e passa a valer sem reiniciar | admin do servidor | [ ] | |
| O5 🟠 | **Papéis acumulados no legado:** `qa_duplo` com `team_lead` na ELE e `reader` geral; `qa_multi` em duas equipes | Permissão = união (OR) dos sujeitos, sem exceder o que o share concede (a máscara **só retira**); `occ bimcde:access:check` mostra os sujeitos usados | admin do servidor | [ ] | |
| O6 🔴 | **Cliente de sync e legado mascarado:** `qa_leitor` altera um arquivo localmente e sincroniza | O servidor não muda; o cliente avisa/restaura; log `escrita negada pela máscara` em nível info; nenhum arquivo apagado (R-08) | `qa_leitor` (desktop) | [ ] | |
| O7 | Compartilhamento **maior** que a obra (share da pasta-mãe `Obras/`) e **menor** (share só de `ARQ`) | Relação "contém": só a obra é mascarada, o restante do share não; "dentro": caminhos deslocados corretos. Pastas acima da obra sem renomear/excluir/compartilhar | `qa_arq`, `qa_dono` | [ ] | |
| O8 🟠 | **Renomear ou mover** a pasta da obra legada pelo dono | A máscara continua (a pasta é achada pelo `fileid`, não pelo nome); `project:list` mostra o caminho novo | `qa_dono` | [ ] | |
| O9 🔴 | Máscara é *fail-open*: com a máscara ligada, `occ app:disable bimcde` e `qa_leitor` edita; reativar e conferir (ver P3) | Ao desativar, volta a edição total (R-11); **anotar**: nada avisa o administrador. Ao reativar a máscara volta, mas o que foi editado no intervalo não é listado (pendência P.1) | `qa_leitor`, admin do servidor | [ ] | |
| O10 | `occ bimcde:repair LEG1`, `occ bimcde:consistency:check LEG1` e `integrity:verify LEG1` | **Limitação conhecida:** o reparo, o GroupSync e a verificação **ignoram obras legadas**. `repair LEG1` e `integrity:verify LEG1` dizem "legacy project, nothing to …"; `consistency:check LEG1` **não escreve nada** e sai com 0, o que parece "tudo certo" (⚪, abrir apontamento para imprimir a mesma mensagem). A única checagem do legado é `access:check`/`acl:list` | admin do servidor | [ ] | |
| O11 🔴 | **Migração do legado:** `occ bimcde:project:create QA4 "Obra Exemplo QA4"`, `team:add` das equipes que faltam, `project:migrate-legacy LEG1 QA4` (simulação), depois `--execute --report=/tmp/migracao.csv` duas vezes | Simulação não altera; cópia (nunca move), sha256 igual na origem e no destino; 2ª execução = `identical`; destino diferente = `conflict` e saída 1; arquivos fora das equipes = `unmapped`; comparar com `dev/tools/compare-trees.py` | admin do servidor | [ ] | |
| O12 | Depois da migração, deixar o legado **somente leitura** (runbook, passo 7) e avisar os usuários do novo caminho `/CDE/QA4 – CDE` | Legado só leitura para todos menos o dono; clientes de sync reconfigurados; espaço dobrado conferido (`du`) | admin do servidor | [ ] | |

## P. Desativar, reativar e atualizar o app (P.1, ADR-010)

Ao reabilitar ou atualizar, o app registra a janela sem ele (`app.reenabled`), agenda a reconciliação no cron (`occ bimcde:reconcile` roda na hora) e mostra o resultado no setup check e numa notificação aos administradores do Nextcloud. Fazer em instância descartável com a obra `QA1` e, se existir, `LEG1`.

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| P1 🔴 | Anotar o estado antes: `occ bimcde:consistency:check`, `integrity:verify --full`, `audit:verify`, `member:list QA1`, número de linhas da auditoria. Depois `occ app:disable bimcde` | Arquivos e shares de `QA1` seguem acessíveis (camada 1 é *fail-safe*); a aba CDE e `/apps/bimcde/` somem; nada é apagado | admin do servidor | [ ] | |
| P2 🔴 | **No intervalo**, fazer mudanças que o app não vê: criar usuário e colocá-lo num grupo `bimcde-*`; remover `qa_arq` do grupo da equipe pelo `occ group:removeuser`; criar, apagar e alterar arquivos na `02_PUBLICADO` como a conta `cde`; renomear um ponto de montagem | O Nextcloud aceita tudo (o app não está lá para vetar nem registrar) | admin do servidor | [ ] | |
| P2b 🔴 | **Trava da conta dona com o app desativado (só descartável, com snapshot):** (a) desativar o app com `occ app:disable bimcde`; conferir o `nextcloud.log` e, depois de reativar, a auditoria global; (b) ainda com o app desativado, `occ user:delete cde` | (a) Mensagem **crítica** no log ("o app CDE BIM foi desativado… NÃO estão mais protegidas contra exclusão") e, ao reativar, a entrada `app.disabled` na auditoria com quem desativou. (b) **Limitação conhecida, sem correção possível pelo app:** a exclusão **passa** e apaga os arquivos de todas as obras, porque a trava (B1–B2) é um listener do app e o Nextcloud não oferece meio de proteger uma conta com o app desligado. Confirmar e restaurar o snapshot. O aviso em destaque está no guia do administrador (conta dona) e no runbook | admin do servidor | [ ] | |
| P3 🔴 | `occ app:enable bimcde` e **reiniciar o PHP-FPM** (A16); abrir `/apps/bimcde/` | Ativa sem erro; o terminal avisa que o app estava desativado desde a hora de P1 e que a reconciliação foi agendada. Auditoria global: `app.disabled` (P1) e `app.reenabled` com a janela. Setup check "CDE BIM: reconciliação" em *info* até o cron rodar. A conta de serviço **não** é mexida | admin do servidor | [ ] | |
| P4 🔴 | Esperar o cron (ou `occ bimcde:reconcile`); depois `occ bimcde:reconcile --json` e o setup check | Grupos `bimcde-*` voltam ao que as participações dizem (o usuário de P2 sai, `qa_arq` volta); a alteração em `02_PUBLICADO` aparece como problema de integridade (notificação aos admins da obra); em `LEG1`, os arquivos alterados no intervalo aparecem, com `!` os de fora das pastas das equipes. Setup check em *aviso* com a contagem; notificação "O CDE BIM ficou desativado…". `occ bimcde:reconcile --ack` tira o aviso. Ponto de montagem renomeado continua só como aviso (`repair --fix-mounts`) | admin do servidor | [ ] | |
| P5 🔴 | `occ bimcde:audit:verify` depois de P4 | Cadeia íntegra; a trilha global tem `app.disabled`, `app.reenabled`, `app.reconciled` e `app.reconciliation_acknowledged` | admin do servidor | [ ] | |
| P6 | **Atualizar com o app desabilitado:** `occ app:disable bimcde`, trocar a pasta pela versão nova, `occ app:enable bimcde` (ou `occ upgrade`) | Migrações rodam uma vez; versão nova; dados e conta de serviço intactos. Comparar com A11 (atualização com o app ativo) | admin do servidor | [ ] | |
| P7 🟠 | **Nextcloud desabilita o app sozinho:** simular trocando temporariamente `max-version` no `info.xml` de uma cópia descartável (ou numa atualização real do NC) e rodar `occ upgrade` | O app aparece desativado com o motivo; o guia manda atualizar o app **antes** do NC (R-11); anotar o que o administrador vê e o que falta no guia | admin do servidor | [ ] | |
| P8 | **Desativar o app com um pedido de revisão/pacote em andamento** ou um job na fila, e reativar | O pedido volta a andar (ReviewRecoveryJob) ou fica claramente parado; sem estado duplicado; nenhuma cópia parcial em `_STAGING` | admin do servidor | [ ] | |
| P9 | **Reativar duas vezes seguidas** (`app:enable` com o app já ativo) e `occ app:disable` com obra encerrada | Idempotente: sem recriar conta, grupos nem pastas; sem erro | admin do servidor | [ ] | |

> **Produção:** `P1`–`P9`, `P2b` e `A16b` (exceto desligar o JIT), `A21`, `B10`, `B11`, `C5g`, `F19`, `J11`, `J12`, `O9`, `Q2`, `Q3` alteram ou desligam coisas. Faça-os numa **cópia descartável** (restauração do backup em outra máquina/VM). Na produção, fique nos passos de leitura e nos marcados sem "descartável".

## Q. Retenção, lixeira, versões, quota e cron

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| Q1 🔴 | Conferir os valores efetivos: `occ config:system:get trashbin_retention_obligation` e `versions_retention_obligation`, e a lixeira da obra na interface | `90, 365` (ou o escolhido); o setup check some. Com o padrão `auto` ou valor curto, o setup check avisa **com o comando** para corrigir | admin do servidor | [ ] | |
| Q2 🟠 | **Expiração da lixeira:** em descartável, `occ config:system:set trashbin_retention_obligation --value="1, 2"`, apagar um arquivo do WIP e rodar `occ trashbin:expire` (comando do app Lixeira) e abrir **Lixeira da obra**. Com `1, 2` só expiram itens com mais de 2 dias: para não esperar, envelhecer o item no banco da cópia descartável (`UPDATE oc_files_trash SET timestamp = timestamp - 259200 WHERE id = '<nome>'`) | Item **dentro** do prazo ainda restaura; depois do prazo some, e a interface não oferece mais o botão nem dá erro. Voltar para `90, 365` | `qa_arq_lider`, admin do servidor | [ ] | |
| Q3 🟠 | **Versões do WIP:** editar o mesmo arquivo do WIP 3 vezes, ver as versões; com retenção curta, `occ versions:expire` (comando do app Versões) | Versões antigas somem **sem afetar** `C0n`/`P0n` (cópias explícitas); o guia avisa que versão de WIP não é garantida (R-03). Confirmar com a linha do tempo da aba CDE | `qa_arq`, admin do servidor | [ ] | |
| Q4 | **Restaurar da lixeira** um arquivo cujo nome agora existe (conflito) e um de equipe cuja pasta foi renomeada | Mensagem clara; nada sobrescrito; o item continua na lixeira ou ganha sufixo | `qa_arq_lider` | [ ] | |
| Q5 🟠 | **Cron real:** conferir **Administração › Configurações básicas** (último cron < 5 min), `occ background-job:list`, e `systemctl status` do timer/cron do sistema | "Cron" como modo; os jobs de A10 têm `last run` recente; com o cron parado por 1 hora, os efeitos (restauração, prazos, grandes revisões) simplesmente esperam e voltam depois (H10, E17, E22) | admin do servidor | [ ] | |
| Q6 | Rodar cada job à mão: `occ background-job:execute <id>` para `DueDatesJob`, `IntegrityJob`, `ReviewRecoveryJob`, `FragmentsCleanupJob` e `RevokeProtectedTokensJob` | Cada um conclui sem exceção no log; rodar **duas vezes** não duplica notificação (L6) nem auditoria | admin do servidor | [ ] | |
| Q7 🟡 | **Espaço em disco:** `df -h` na pasta de dados antes/depois de aprovar um IFC de ~100 MB e de arquivá-lo | Uso ≈ WIP + `_STAGING` (limpo no fim) + `C` + versões; conferir que `_STAGING` **volta a zero** e anotar a multiplicação para o guia de capacidade (R-06) | admin do servidor | [ ] | |
| Q8 🟡 | **Desempenho do `IntegrityJob`** com a obra cheia: `time occ bimcde:integrity:verify QA1` e com `--full` | Anotar o tempo por GB (em ARM64); o job diário não passa de poucos minutos e não derruba o PHP (memória/timeout de CLI) | admin do servidor | [ ] | |

## R. Vários usuários ao mesmo tempo

Use duas ou mais janelas/contas e, quando possível, dois operadores. Os testes E18 (duas abas aprovando) e K20d (dois no mesmo IFC) já cobrem casos isolados.

| # | Passo | Resultado esperado | Quem | OK | Obs. |
|---|---|---|---|---|---|
| R1 🔴 | **Dois administradores** adicionam **a mesma** participação ao mesmo tempo (duas abas) | Uma é criada; a outra recebe "participação já existe"; um único registro (`occ bimcde:member:list QA1`). **Risco conhecido no código:** a duplicidade é conferida por leitura antes de inserir, e a tabela `bimcde_members` não tem índice único; duas inserções simultâneas podem passar. Se aparecerem duas linhas iguais, abrir apontamento (🟡: o acesso não muda, mas encerrar uma deixa a outra ativa) | `qa_gestor`, `qa_duplo` | [ ] | |
| R2 🔴 | Enquanto `qa_arq` envia para revisão, `qa_gestor` **encerra a participação** dele (e depois `qa_arq_lider` cancela o pedido em paralelo) | Estados consistentes; sem pedido "fantasma"; a recusa do envio ou o cancelamento vem com mensagem; auditoria na ordem certa | `qa_arq`, `qa_gestor` | [ ] | |
| R3 | **Dois líderes** (ARQ) decidem o mesmo pedido: um aprova, outro rejeita ao mesmo tempo | Uma decisão vence, a outra recebe conflito; um único `C0n` ou o pedido rejeitado, nunca os dois | `qa_arq_lider`, `qa_multi` | [ ] | |
| R4 🔴 | Autor **edita o arquivo no cliente de sync** enquanto o líder aprova | A cópia compartilhada tem o conteúdo **enviado** (sha256 do congelado); a edição nova vira WIP seguinte; sem erro de lock | `qa_arq`, `qa_arq_lider` | [ ] | |
| R5 | Três pessoas **criam apontamentos** juntas na mesma obra e comentam o mesmo apontamento | Numeração `QA1-000n` sem repetição nem salto; nenhum comentário perdido | `qa_arq`, `qa_ele`, `qa_gestor` | [ ] | |
| R6 | **Criar obra** (`QA5`) enquanto outra pessoa adiciona membros em `QA1` e aprova um pacote | Sem deadlock nem erro 500; o `GroupSyncService` não mistura obras; auditoria de cada obra íntegra (`audit:verify`) | `qa_gestor`, `qa_coord` | [ ] | |
| R7 | **Pacote:** duas pessoas enviam pacotes com o mesmo contêiner; contratante aceita enquanto a coordenadora rejeita | Só um pacote por contêiner (G5); decisão única; contêiner nunca fica reservado para sempre | `qa_coord`, `qa_contrat` | [ ] | |
| R8 🟡 | **10+ usuários** (ou um script com cookies de sessão de teste) abrindo a lista de obras e as abas pesadas ao mesmo tempo | Tempo de resposta aceitável; sem erro 500; sem estouro do pool de workers do FPM (`pm.max_children` no log: `server reached pm.max_children`) | vários | [ ] | |
| R9 | **Sincronização de 3 clientes desktop** no mesmo WIP durante uma aprovação | Nenhuma conflict copy no WIP por causa do app; clientes terminam sincronizados | `qa_arq`, `qa_arq_lider`, `qa_multi` | [ ] | |

## S. Varredura final dos comandos `occ`

Rode **depois** dos blocos acima, na obra `QA1` (e `LEG1`/`QA4`, se existirem), e cole as saídas **sem dados reais** no relatório. É o "painel de saúde" do app.

| # | Comando | Resultado esperado | OK | Obs. |
|---|---|---|---|---|
| S1 🔴 | `occ list \| grep bimcde` e `occ bimcde:<comando> --help` de cada um (23 comandos: `access:check`, `acl:list`, `acl:set`, `audit:export`, `audit:verify`, `backup:mark-verified`, `consistency:check`, `integrity:verify`, `member:add`, `member:list`, `member:remove`, `project:create`, `project:import-legacy`, `project:list`, `project:mask`, `project:migrate-legacy`, `project:sensitive`, `protection:confirm`, `protection:unlock`, `repair`, `service-account:harden`, `setup`, `team:add`) | Todos listados; ajuda no idioma do usuário que roda o `occ`; cada comando está descrito em `docs/admin-guide/pt_BR/occ.md` e `en/occ.md` (conferir que a ajuda e o guia dizem o mesmo) | [ ] | |
| S2 | `occ bimcde:project:list` e `occ bimcde:member:list QA1 --all` (sem `--all` só as ativas) | Obras com código, modo (iso/legacy) e estado; participações ativas e encerradas | [ ] | |
| S3 🔴 | `occ bimcde:consistency:check` (sem argumento e por obra), com `--json` | Sem divergência na obra sã; saída 0; `--json` válido (`python3 -m json.tool`) | [ ] | |
| S4 🔴 | `occ bimcde:integrity:verify QA1 --full --json` | Sem problemas; contagem de arquivos = número real; saída 0 | [ ] | |
| S5 🔴 | `occ bimcde:audit:verify` (todas as cadeias) e `occ bimcde:audit:export QA1 -o /tmp/qa1-audit.json` seguido de `occ bimcde:audit:verify --file /tmp/qa1-audit.json` | Cadeia íntegra; exportação nova (não sobrescreve arquivo existente); a verificação do arquivo confere com o banco | [ ] | |
| S6 | `occ bimcde:access:check <conta> QA1 <caminho>` para 1 conta de cada papel × 4 caminhos (WIP próprio, WIP alheio, `01_COMPARTILHADO`, `02_PUBLICADO`) | Igual ao simulador (C11) e ao que o Arquivos mostra; vira a **matriz de referência** para o relatório | [ ] | |
| S7 | `occ bimcde:repair QA1 --dry-run` e sem `--dry-run` numa obra sã | Dry-run sem mudança; reparo real "nada a fazer" e sem alterar datas/auditoria além do registro do reparo | [ ] | |
| S8 | `occ bimcde:setup` (sem opções) e `occ bimcde:backup:mark-verified` | Situação da conta/retenção/criadores correta; o backup só é marcado depois de J12 | [ ] | |
| S9 | Saída e código de retorno de cada comando com **argumento inválido** (obra inexistente, usuário inexistente, caminho com `..`) | Mensagem clara, código ≠ 0, nada alterado, sem stack trace | [ ] | |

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
- **pendências pós-0.5 (`PROGRESS.md`)**, cujo comportamento atual os blocos P e A16 apenas registram:
  - P.1 (reconciliação): nas obras legadas só **lista** o que mudou no intervalo, sem saber quem mudou e sem desfazer nada;
  - P.3: CI só em PHP 8.3 (8.4 e 8.5 sem cobertura automática) e o guia ainda não manda reiniciar o PHP-FPM depois de copiar o app.

**Candidatos a apontamento (não são limitações aceitas).** O primeiro foi conferido no código do núcleo do NC 35; os demais ficam para confirmar na execução:

- a busca de contas do seletor de membros não mostra contas desabilitadas (filtro do `UserPlugin` do núcleo; C5i);
- mudança manual num grupo `bimcde-*` é só auditada, não desfeita até o próximo reparo (F19);
- participação duplicada possível em corrida, sem índice único (R1);
- `consistency:check` de obra legada não imprime nada (O10).

**Corrigidos depois da primeira revisão (conferir na execução):** o gestor se adiciona pela interface (botão "Adicionar a mim mesmo" e a própria conta nos resultados, C5c); trava do último administrador na interface, na API e no `occ` (C5g); motivo obrigatório também na API e no `occ member:remove` (C7b); `docs/api.md` passou a documentar a senha de aplicativo com `OCS-APIRequest` nas rotas fora do OCS (F13); a desativação do app grava `app.disabled` na auditoria e um alerta crítico no log, e o risco de excluir a conta dona com o app desativado está em destaque no guia do administrador (P2b, continua sem trava possível).

**Não é defeito:** aprovar exige ser líder da equipe do pedido, e ser Administrador do CDE não basta (C5b3). É o desenho do fluxo (`ReviewService::assertLead`); a autorização e a aceitação de pacotes pela mesma pessoa também são permitidas por desenho, com auditoria (G13).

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
| A | 26 | | | |
| ... (B a S) |

Contar os passos com sufixo (`A15`, `C5b`…) como testes à parte e registrar a plataforma (A15) no cabeçalho.

Falhas: <id> — resumo — apontamento <link>
Decisão: [ ] aprovado  [ ] aprovado com ressalvas  [ ] reprovado
```
