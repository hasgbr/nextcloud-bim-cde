# Revisão N3 — etapa 3.4 (pontos de vista 3D)

Revisor: subagente Opus, somente leitura, em 2026-12-06. Escopo: `bcfSpace.ts`, `ViewpointService.ts`, `IfcEngine` (câmera), rota da imagem, `IssuesPanel`, `PageController`.

## Sem achados relevantes
- **Matemática da conversão** (troca de eixos `(x,y,z)↔(x,z,-y)`, matriz base inteira para pontos e só rotação para direções, lado removido do plano de corte, ortogonalização do "para cima", casos degenerados): correta e coerente com a convenção da própria That Open.
- **Segurança**: `NoCSRFRequired` na leitura da imagem é aceitável (sem efeito colateral, sem CORS, cookie `SameSite=Lax` não vai em `<img>` de outro site; sessão, papel e limite de taxa continuam). Tipo do conteúdo fixo pela extensão escolhida pelos bytes mágicos, `nosniff` e CSP `default-src 'none'; sandbox`. Sem IDOR (`find()` confere obra e apontamento). `IssuesPanel` só usa `textContent`. `issue` e `viewpoint` do `PageController` passam por regex de GUID.

## Achados e o que foi feito
| # | Gravidade | Achado | Tratamento |
|---|---|---|---|
| 1 | alta | `setCameraState` copiava o "para cima" da câmera para `three.up` e chamava `updateCameraUp()`: muda o eixo de órbita do camera-controls para o resto da sessão e a câmera pula no quadro seguinte | **Corrigido**: o eixo vertical do controle continua o do mundo; só posição e direção são restauradas. O giro (roll) de pontos de vista de outras ferramentas não é reproduzido (documentado) |
| 2 | média | O zoom ortográfico era escrito em `three.zoom`, que o camera-controls devolve ao valor próprio no quadro seguinte | **Corrigido**: `controls.zoomTo` |
| 3 | média | O teto de 20000 componentes só valia para a visibilidade; o servidor limita o JSON a 512 kB (≈ 13000 GUIDs no total), então seleções ou cores grandes davam "Viewpoint too large" e perdiam tudo | **Corrigido**: orçamento de 12000 GUIDs no total; descarta visibilidade, depois cores, depois seleção, com aviso para cada uma (teste unitário) |
| 4 | baixa | `Cache-Control: private, max-age=3600` na imagem: continua exibida até 1 h depois de excluir o ponto de vista ou perder o acesso | **Corrigido**: `private, no-cache` |
| 5 | baixa | GUIDs sem `encodeURIComponent` na URL da imagem | **Corrigido** (defesa em profundidade) |

Observações: o `field_of_view` já é limitado a (0, 180) pelo `ViewpointValidator`; cores inválidas são ignoradas sem aviso (aceito: o formato é validado pelo servidor na gravação).
