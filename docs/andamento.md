## Onde paramos
- Cards #1 a #18 commitados; #19 (README) pronto, falta commit. 641 testes verdes, todos sem LLM.
- `README.md` com todas as seções; GIF referenciado em `docs/demo.gif` (card 20).
- Eval de perguntas com 17 (3B: ferramenta 59%, valor 35%; q16/q17 de contas certas). Tabelas em `README.md` e `evals/README.md`.
- Serviço `worker` no compose (filas default e llm); smokes 05, 09 e 18 pausam o worker e religam no fim. Depois de mudar código: `docker compose restart worker`.
- `qwen2.5:3b` segue padrão. Ponto fraco: totais vão para `list_transactions`.
- O usuário vai revisar tudo no final (antes do #21): telas do Filament (Perguntas, detalhe da transação, Contas) e o código dos cards.

## Próximo passo
- `scripts/board start 20`: GIF de 30-60 s (importar, ver categorizado, corrigir um, perguntar) em `docs/demo.gif`.
