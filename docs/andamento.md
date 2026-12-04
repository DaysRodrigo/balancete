## Onde paramos
- Cards #1 a #16 commitados. 548 testes verdes, todos sem LLM; pint limpo.
- Primeira execução real (`qwen2.5:3b`, 04/12): ferramenta 47%, valor 27%. Somas vão quase todas para `list_transactions`; q08/q09 sem ferramenta. Detalhe em `evals/results/2026-12-04.json`.
- `eval:questions --model=X` numa transação desfeita: apaga as transações do banco só dentro dela, carrega history.csv e test.csv rotulados `user` sem embeddings, relógio fixo em 2026-12-31 (só durante as perguntas).
- 15 perguntas em `evals/questions.json` (7 sum_by_category, 4 list_transactions, 4 top_counterparties); gabarito conferido por `tests/Feature/Evals/QuestionsAnswerKeyTest.php` chamando as ferramentas.
- Métricas: ferramenta certa (chamada sem erro), valor certo (no texto e vindo de ferramenta), ambos; tokens/latência das `llm_calls` "chat". JSON do dia com `"eval": "questions"`, sem texto de pergunta ou resposta.
- Evals (#15): `qwen2.5:3b` com few-shot 94% (sem: 76%), em `evals/results/2026-12-03.json`.
- App em `America/Sao_Paulo` (`APP_TIMEZONE`). Ollama com `OLLAMA_KEEP_ALIVE=30m`.
- README (card 19) precisa citar: MCP stdio é para cliente local, `APP_DEBUG=false` fora de dev, MCP HTTP com token como próximo passo.
- Conferência visual do Filament (Perguntas, detalhe da transação) pendente com o usuário.

## Próximo passo
- `scripts/board start 17`: comparações (2 modelos, com/sem few-shot) nos dois evals; ver se o 7B escolhe melhor a ferramenta de soma.
- Calibrar `review_threshold` com os números.
