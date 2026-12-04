# That Open Engine (viewer IFC): stub, a completar na etapa 0.5/2.1

- **Etapa:** 0.4 (stub). **Completar** depois do `npm install` da 0.5 e antes da 2.1, lendo `node_modules/@thatopen/*/dist/**/*.d.ts`.
- **Nível:** a leitura e o registro são N2; a conversão de eixos e os viewpoints BCF (2.3/3.4) são revisados por N3.

## Versões-alvo (npm, verificadas na fase de planejamento)

| Pacote | Versão | Licença |
|---|---|---|
| `@thatopen/components` | 3.6.0 | MIT |
| `@thatopen/components-front` | 3.6.1 | MIT |
| `@thatopen/fragments` | 3.6.1 | MIT |
| `@thatopen/ui` | 3.4.36 | MIT (opcional; a UI do app é Vue + `@nextcloud/vue`) |
| `web-ifc` | 0.0.81 | MPL-2.0 |
| `three` | a versão exigida pelo `peerDependencies` de `@thatopen/components` 3.6.0 (anotar aqui) | MIT |
| `pdfjs-dist` | 6.x (anotar a exata) | Apache-2.0 |

Fixar as versões **exatas** no `package.json` (sem `^`), porque a API da That Open muda entre minors.

## Itens a registrar (com arquivo `.d.ts` e linha)

1. `Components`, `Worlds`, `SimpleScene`, `SimpleRenderer`/`PostproductionRenderer`, `OrthoPerspectiveCamera`: inicialização e `dispose()`.
2. `FragmentsManager.init(workerUrl)`: de onde vem o worker (`@thatopen/fragments/dist/Worker/worker.mjs`?) e como servi-lo de `js/vendor/` (mesma origem, CSP `'self'`).
3. `IfcLoader.setup({ wasm: { path, absolute } })` e `load(buffer, …)`: caminho do `web-ifc.wasm`.
4. Exportação e importação de fragments (cache `.frag` da 2.2): nome real do método (`getBuffer`/`exportFragments`/…).
5. GlobalId de um item selecionado (para `components.selection` do BCF).
6. `Hider`, `Clipper`, `LengthMeasurement`/`AreaMeasurement`, `Highlighter` (components-front), `Classifier`, árvore espacial.
7. `Viewpoints` e `BCFTopics`: verificar se já fazem a ida e volta com BCF (câmera, seleção, visibilidade, cores, cortes) e se tratam **Y-up (three.js) × Z-up (IFC/BCF)**. Se sim, usar (plano 3.4).
8. `IDSSpecifications` (verificação IDS opcional na 5.7).
9. Requisito de `SharedArrayBuffer`/COOP-COEP: verificar se o `web-ifc` multithread exige. Se exigir, usar o build single-thread, porque o NC não envia COOP/COEP por padrão.

## Fontes
- `node_modules/@thatopen/components/dist/index.d.ts` (e demais pacotes)
- `docs.thatopen.com` (tutoriais da v3)
- Repositório `github.com/ThatOpen/engine_components` (tag da versão instalada)
