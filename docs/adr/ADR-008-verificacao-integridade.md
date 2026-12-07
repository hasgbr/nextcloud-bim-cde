# ADR-008 — Verificação de integridade: amostra diária, janela de graça e resultado na configuração

- **Status:** aceito (etapa 5.11, 2026-12-07)
- **Contexto:** os riscos R-02 (alteração fora do fluxo) e R-09 (deriva entre banco e arquivos) pedem detectar arquivos adulterados, apagados ou sem registro nas áreas controladas. Ler o SHA-256 de todos os arquivos todo dia não escala (IFC de centenas de MB), e uma aprovação troca arquivo e registro em passos, então uma leitura no meio dela veria divergência legítima.

## Opções consideradas
1. **Ler tudo todo dia.** Simples e completo, mas caro em obras grandes.
2. **Só existência e tamanho.** Barato, mas não pega alteração de mesmo tamanho.
3. **Existência e tamanho de todos + SHA-256 do que mudou (`mtime` posterior à execução anterior) + amostra determinística de 10% por dia; `--full` lê tudo.** Cobre a alteração recente e relê todo arquivo em ~10 dias.
4. Guardar o resultado numa tabela nova **ou** na configuração do app.

## Decisão
- Opção 3. A amostra é `crc32(fileId:data) % 100 < 10`: determinística por arquivo e dia (a mesma execução repetida lê os mesmos), muda a cada dia. Janela de graça de 30 minutos (`--grace`): arquivo mexido há menos que isso fica para a próxima execução (`deferred`).
- O tamanho vem do **armazenamento** (`Storage::filesize`), nunca do cache de arquivos (que já mostrou valor defasado em teste).
- O resultado da última verificação fica na **configuração do app** (`integrity_<id>`, lazy, JSON limitado a 100 problemas), sem migration: é estado derivado e regenerável, e a sidebar/aba Auditoria só o leem. A auditoria e a notificação só disparam quando o estado muda (ok → falha, ou conjunto de problemas diferente); a volta ao normal audita `integrity.recovered`.
- Órfãos: só em `01_COMPARTILHADO/<EQ>`, `02_PUBLICADO/<EQ>` e pastas de ID em `03_ARQUIVADO/<EQ>`; o WIP não é conferido.
- O que a execução anterior **adiou** (graça) ou achou com **problema** é sempre relido na seguinte (`watch` no resultado guardado); o adiamento vale por no máximo duas execuções seguidas. Contêineres com aprovação ou publicação em andamento ficam para depois.
- A cópia vigente precisa estar na pasta esperada (`misplaced` se não estiver) e o `mtime` vem do armazenamento.
- Nada é consertado automaticamente: restaurar é decisão de quem opera (runbook).

## Consequências
- Custo diário proporcional ao que mudou + 10%; uma adulteração sem mudança de `mtime` (mtime restaurado à mão) só é pega pela amostra ou por `--full`.
- As cópias arquivadas de revisões antigas só têm a existência do contêiner conferida (o SHA delas está na auditoria, não no registro de decisões).
- Resultado na configuração do app: o Apache guarda esse cache por alguns segundos, então a interface pode mostrar o resultado anterior logo após uma execução pelo `occ`.
- Quem altera arquivo **e** banco esconde a adulteração; a defesa é a exportação assinada da trilha ([ADR-007](ADR-007-auditoria-encadeada.md)) e o backup.
