# That Open Engine e web-ifc (viewer IFC): API verificada

- **Etapa:** 0.4 (stub), concluído antes da 0.9 com a leitura dos pacotes publicados. Fonte primária: os tarballs do npm (`npm pack`) dos pacotes abaixo, lidos num diretório de rascunho, **sem** instalar no projeto. As linhas citadas são de `package/dist/index.d.ts` (ou do `.mjs` indicado) de cada tarball.
- **Nível:** leitura N2; a conversão de eixos e os viewpoints BCF (2.3/3.4) passam por revisão N3.

## 1. Versões e licenças

| Pacote | Versão | Licença | Dependências relevantes |
|---|---|---|---|
| `@thatopen/components` | 3.6.0 | MIT | peers: `@thatopen/fragments ~3.6.0`, `camera-controls >=3.1.2`, `three >=0.182.0`, `web-ifc >=0.0.77`; deps: `fast-xml-parser 5.7.2`, `jszip 3.10.1`, `three-mesh-bvh 0.9.9` |
| `@thatopen/components-front` | 3.6.1 | MIT | peers: os mesmos + `potree-core ^2.0.15` (nuvem de pontos; avaliar se é exigido em runtime); deps: `earcut` |
| `@thatopen/fragments` | 3.6.1 | MIT | peers: `three >=0.182.0`, `web-ifc >=0.0.77`; deps: `flatbuffers 25.2.10`, `pako 2.1.0`, `lru-cache`, `xxhash-wasm`, `earcut` |
| `web-ifc` | 0.0.81 | MPL-2.0 | sem dependências; traz `web-ifc.wasm`, `web-ifc-mt.wasm` e `web-ifc-node.wasm` |
| `three` | 0.187.0 (última no npm na data; o peer exige ≥ 0.182.0) | MIT | — |
| `camera-controls` | 3.1.2 | MIT | — |
| `pdfjs-dist` | 6.5.438 | Apache-2.0 | — |
| `@thatopen/ui` | não usar | MIT | a UI do app é Vue + `@nextcloud/vue` |

**Conferência em 2026-12-05 (etapa 2.1):** todas as versões da tabela são as últimas publicadas no npm. Na etapa 2.1, fixar as versões **exatas** (sem `^`) no `package.json`: a API da That Open muda entre minors.

## 2. Inicialização e descarte (item 1)
- `Components` (`components` d.ts l.1639) tem `dispose()` (l.1720). Todos os componentes implementam `Disposable` com `dispose()` e `onDisposed`.
- `SimpleScene` (l.5798, `setup()` l.5813), `SimpleRenderer` (l.5603), `OrthoPerspectiveCamera` (l.4774), `Grids` (l.3563), `Raycasters` (l.4956).
- Na 2.2, `IfcEngine.dispose()` chama `components.dispose()`, o que descarta mundos, fragments e o loader.

## 3. Worker de fragments: servir localmente, nunca do unpkg (item 2) ⚠
- `FragmentsManager.init(workerURL: string, options?)` (l.3490).
- O caminho recomendado pela documentação, `FragmentsManager.getWorker()` (l.3454), **baixa o worker de `unpkg.com`** e devolve uma URL `blob:`. Ele delega a `FragmentsModels.getWorker()` (fragments d.ts ~l.2262).
- Para o app, isso é **inaceitável**: traz dependência de CDN externa, quebra a CSP do NC (`connect-src`), não funciona em servidor sem internet e vaza o uso a terceiros.
- Alternativas no próprio pacote:
  1. **(escolhida)** o export `@thatopen/fragments/worker`, que aponta para `dist/Worker/worker.mjs` (`package.json` → `exports["./worker"]`). O Vite copia o arquivo para `js/vendor/fragments-worker.mjs` e o app chama `fragments.init(generateFilePath('bimcde', 'js', 'vendor/fragments-worker.mjs'))`. Fica na mesma origem; a CSP precisa de `worker-src 'self'`. Confirmar na 2.1 se o worker é *module worker* (`type: 'module'`).
  2. `import '@thatopen/fragments/inline'` registra o worker em base64 (`FragmentsModels.registerInlineWorker`, l.~2256) e o `getWorker()` passa a criar uma URL `blob:` sem rede. Exige `worker-src blob:` e aumenta o bundle. Fica como alternativa se a opção 1 falhar.
- `dist/bundled-worker-url.mjs` usa `new URL('./Worker/worker.mjs', import.meta.url)`. Com o Vite em modo lib isso pode não ser reescrito; por isso a cópia explícita.

## 4. IfcLoader e WASM do web-ifc (item 3) ⚠
- `IfcLoader.setup(config?: Partial<IfcFragmentSettings>): Promise<void>` (l.4064); `IfcFragmentSettings.wasm = { path, absolute, logLevel? }` e `autoSetWasm` (l.3982–4005).
- Com `autoSetWasm: true` (o **padrão**), o loader consulta `https://unpkg.com/@thatopen/components@<release>/package.json` e define `wasm.path = https://unpkg.com/web-ifc@<ver>/` (`index.mjs` l.11364 e l.11379). Também é **inaceitável** (mesmos motivos do item 3).
- Configuração do app: `await ifcLoader.setup({ autoSetWasm: false, wasm: { path: generateFilePath('bimcde', 'js', 'vendor/web-ifc/'), absolute: true } })`. O Vite copia `node_modules/web-ifc/web-ifc.wasm` para `js/vendor/web-ifc/`.
- `load(data: Uint8Array, coordinate: boolean, name: string, config?)` (l.4112) devolve um `FragmentsModel`. Por padrão importa só os atributos e relações essenciais; `config.instanceCallback(importer)` permite `addAllAttributes()` e `addAllRelations()` (exemplo na l.~4100).
- CSP: o WASM exige `'wasm-unsafe-eval'` (via `allowEvalWasm`, ver `nc35-frontend.md`).

## 5. Threads, SharedArrayBuffer e COOP/COEP (item 9)
- `IfcAPI.Init(customLocateFileHandler?, forceSingleThread?)` (web-ifc d.ts l.296). O `web-ifc-api.js` (l.75866) só usa o build multithread (`web-ifc-mt.wasm`) quando `self.crossOriginIsolated` é verdadeiro.
- O Nextcloud não envia COOP/COEP, então a página não fica *cross-origin isolated* e o web-ifc cai **sozinho** no single-thread. **Não** é preciso copiar `web-ifc-mt.wasm`. O `IfcLoader` chama `Init(customLocateFileHandler)` sem forçar (`components` `index.mjs` l.11334).

## 6. Cache de fragments (item 4, etapa 2.2)
- Exportar: `FragmentsModel.getBuffer(raw?: boolean): Promise<ArrayBuffer>` (fragments d.ts l.1707). O padrão é comprimido (deflate).
- Importar: `FragmentsModels.load(buffer, { modelId, camera?, raw?, onProgress?, … })` (l.2411); pelo `FragmentsManager`, via `fragments.core.load(...)` (`get core()` em components l.~3476).
- O `.frag` vai para o `IAppData` conforme a etapa 2.2.

## 7. GlobalId de itens (item 5)
- `FragmentsModel.getGuidsByLocalIds(localIds: number[])` (l.1702) e `getLocalIdsByGuids(guids: string[])` (l.1627).
- Seleção e visibilidade usam `ModelIdMap` (`{ [modelId]: Set<localId> }`), e o BCF usa o IfcGuid. Converter com essas duas funções.
- Propriedades: `getItemsData(ids, config?)` (l.1826).

## 8. Ferramentas (item 6)
- `components`: `Hider.set(visible, modelIdMap?)` (l.3636) e `isolate(modelIdMap)` (l.3643); `Clipper` (l.1368, com `setup` l.1540); `Classifier` (l.1219, árvore espacial e classificações).
- `components-front`: `Highlighter` (l.1954), `LengthMeasurement` (l.2516), `AreaMeasurement` (l.197), `VolumeMeasurement` (l.5203), `Outliner` (l.3355).
- A ligação exata (eventos de seleção e de criação de medidas) fica para a 2.3, lendo os tutoriais da v3.

## 9. Viewpoints e BCFTopics (item 7) ⚠ revisão N3 na 3.4
- `BCFTopics` (l.540): `setup(config?)`, `export(topics?) → Promise<Blob>` (`.bcfzip`, l.625) e `load(data: Uint8Array)` (l.643), que importa `.bcfzip` e cria viewpoints e tópicos. Versões `BCFVersion = "2.1" | "3"` (l.774), com `fallbackVersionOnImport`.
- `Viewpoint` (l.7013):
  - campos no formato da BCF-API: `camera`, `selectionComponents`, `exceptionComponents`, `componentColors`, `defaultVisibility`, `clippingPlanes`, flags de spaces e openings;
  - métodos `go()`, `updateCamera(takeSnapshot?)`, `takeSnapshot()`, `applyVisibility()`, `toJSON(): BCFViewpoint` (JSON da BCF-API) e `serialize(version?) → XML` (l.7207). `ViewpointCamera` usa `camera_view_point`, `camera_direction`, `camera_up_vector` e `aspect_ratio` (l.~7247).
- **Conversão de eixos (Y-up three.js × Z-up IFC/BCF):** é feita pela biblioteca.
  - Na importação de XML, `(X, Y, Z)` do BCF vira `(X, Z, −Y)` (`index.mjs` l.~19917).
  - No `serialize()`, `(x, y, z)` vira `(x, −z, y)` e a posição recebe o inverso de `fragments.baseCoordinationMatrix` (l.~21556–21570).
- **Limitações encontradas (tratar na 3.4):**
  1. Na importação, `camera_up_vector` fica `{0,0,0}` (comentário `TODO: Better define camera_up_vector`, l.~19932).
  2. No export, o *up vector* é calculado girando a direção 90° em X, o que é uma aproximação, não o *up* real da câmera.
  3. A importação aplica a conversão de eixos, mas não fica claro se aplica a `baseCoordinationMatrix`. É preciso testar a ida e volta com um modelo deslocado da origem.
- **Decisão provisória (3.4):** usar `Viewpoint.toJSON()`/`set()` para câmera, seleção, visibilidade, cores e cortes, e gravar o *up vector* real a partir da câmera do `camera-controls`, corrigindo a aproximação. O `.bcfzip` do app continua sendo gerado pelo nosso `BcfZipWriter` (3.6, validado por XSD). O `BCFTopics.export` serve só como referência e teste cruzado.

## 10. IDS (item 8)
- `IDSSpecifications` (l.3931): `load(xml: string): IDSSpecification[]` (l.3968) e `export(info, specs?)` (l.3978); facetas com `serialize()`. A etapa 5.7 avalia a execução da verificação e o custo no cliente.

## 11. Consequências para o plano
- **2.1:** copiar para `js/vendor/` o `fragments` worker e o `web-ifc.wasm`; CSP com `worker-src 'self'` e `wasm-unsafe-eval`. **Nenhuma** requisição a `unpkg.com`: o e2e da 2.1 deve falhar se houver uma (capturar `page.on('request')`).
- **2.2:** cache com `getBuffer()` e `core.load()`.
- **3.4:** testes de ida e volta com câmera fora da origem e *up vector* não trivial; corrigir as limitações acima.
- **`potree-core`:** é peer do `components-front`. Na 2.1, verificar se o import de `Highlighter` ou das medições puxa potree; se puxar, instalar (MIT) ou isolar o import.

## Fontes
- Tarballs npm: `@thatopen/components@3.6.0`, `@thatopen/components-front@3.6.1`, `@thatopen/fragments@3.6.1`, `web-ifc@0.0.81` (lidos em 2026-12-04).
- `docs.thatopen.com` (tutoriais da v3, a consultar na 2.3).
