## Onde paramos
- Cards #1 a #14 commitados. Card #15 (evals da categorização) pronto, falta commit. 509 testes verdes, todos sem LLM; pint limpo.
- `php artisan eval:categorize --model=X --fewshot=on|off` mede só a camada 2 (`CategorizeTransaction::categorizeWithLlm`, sem regras) numa transação sempre desfeita: history.csv entra como `user` com embedding, test.csv é categorizado linha a linha, métricas lidas antes do rollback (inclusive `llm_calls`).
- Rótulos `user`/`rule` já existentes no banco ficam fora da busca de vizinhos durante a execução, para o resultado depender só do dataset.
- Métricas: acerto geral e por categoria, 5 confusões, Revisar x aceitas direto (com acerto de cada), tokens e latência das chamadas `categorize`. Sem categoria conta como erro ("Sem categoria").
- Resultado acrescentado em `evals/results/AAAA-MM-DD.json` (lista de execuções; erros só com linha, categorias e confiança, nunca descrição).
- `php artisan balancete:seed-history` carrega o history.csv no banco de dev (conta "Histórico (evals)"), idempotente pelo fingerprint; completa embeddings faltantes.
- Leitura do CSV reaproveitada de `ParseImport::parse()` via `App\Actions\LoadEvalDataset`.

## Próximo passo
- Rodar `bash tests/smoke/15-eval.sh` (alguns minutos; grava 2 execuções reais no JSON do dia) e commitar o #15 com o ok do usuário.
- Com os números, calibrar `review_threshold` e preparar a tabela do README (sem/com exemplos, 2 modelos).
- Depois, o próximo card do quadro.
