## Onde paramos
- Cards #1 a #8 commitados. Card #9 pronto com as correções da revisão de segurança, falta commit.
- `CategorizeTransaction`: regra grava e depois o embedding; sem regra, embedding e até 5 vizinhos por cosseno (só `user`/`rule`, mesma `direction`, nunca o próprio nem texto com cara de instrução), descrição dos exemplos cortada em 80.
- O LLM só vê e só pode responder categorias do tipo da `direction`; fora do enum, confiança fora de 0..1 ou `InvalidAiResponse`: tenta 1 vez de novo, depois fica sem categoria.
- Confiança gravada é nossa: min(modelo, concordância dos exemplos), 0,5 sem exemplos, 0 se a descrição parece instrução (`INSTRUCTION_MARKERS`). `reason` sem caracteres de controle, cortado em 300.
- Fila "Revisar" = escopo `Transaction::needsReview()` (sem categoria, ou `llm` abaixo de 0,7 em `config/balancete.php`).
- `CategorizeBatch`: 10 ids, fila `llm`, `tries` 1; worker roda `--queue=default,llm`. Categorização com timeout próprio (30 s) e 150 tokens. Importação até 5000 linhas; falha ao despachar não marca a importação como falha.
- 232 testes verdes. Smokes 05 e 09 passam; no 09 a injeção volta como despesa com confiança 0 e vai para "Revisar".
- Regra para o card #11: o Filament nunca renderiza `reason` nem descrição como HTML.

## Próximo passo
- Commit do card #9 (com o ok do usuário).
- Depois, `scripts/board start 10`: log de toda chamada ao LLM em `llm_calls`.
