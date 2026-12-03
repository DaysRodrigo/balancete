## Onde paramos
- Cards #1 a #9 commitados. Card #10 pronto, falta commit.
- `CategorizeTransaction`: regra primeiro; sem regra, embedding, até 5 vizinhos `user`/`rule` da mesma `direction` e LLM só com categorias do tipo da `direction`. Resposta inválida: 1 nova tentativa, depois fica sem categoria e vai para "Revisar" (`Transaction::needsReview()`, limite 0,7 em `config/balancete.php`).
- Log: `LlmCall::record()` é chamado no `finally` de `PrismCategorizer` e `PrismEmbedder`, então toda chamada (sucesso ou falha) vira uma linha em `llm_calls`.
- Guarda provedor, modelo, finalidade (`categorize`/`embed`), tokens do `usage` do Prism, latência (hrtime), sucesso e `prompt_hash` (sha256 do texto já mascarado; no categorize, system + prompt).
- `error` só tem a classe da exceção e o status HTTP, nunca a mensagem. Falha ao gravar o log vira `Log::warning` só com a classe e não quebra a chamada (insert em savepoint, para não abortar a transação do chamador).
- 244 testes verdes. Smoke 09 passa e agora confere `llm_calls` (160 embed, 10 categorize, hash de 64, nenhuma descrição em coluna alguma).
- Regra para o card #11: o Filament nunca renderiza `reason` nem descrição como HTML.

## Próximo passo
- Commit do card #10 (com o ok do usuário).
- Depois, `scripts/board start 11`: fila "Revisar" + correção no Filament + sugestão de regra na 3ª correção igual.
