## Onde paramos
- Cards #1 a #18 commitados. 641 testes verdes, todos sem LLM.
- #18: `bills.direction` (in|out, padrão `out`), índices únicos em `reconciliations`, `ReconcileBills` (candidato = mesma direção, valor exato, ±3 dias; contraparte por palavras do nome da conta, limiar 0,6). Roda no fim do `ParseImport` e em "Conciliar agora"; "Contas" no Filament com "Conciliar manualmente".
- Eval: `evals/dataset/bills.csv` + q16/q17 de `open_bills` (17 perguntas); conciliação fica fora do eval. Tabela do `evals/README.md` ainda é das 15 perguntas.
- Smoke `tests/smoke/18-reconcile.sh` passou no ambiente real (sem Ollama).
- Comparações em `evals/README.md`: few-shot 76%→94% no 3B; perguntas 3B 47% ferramenta / 27% valor. `qwen2.5:3b` segue padrão.
- README (card 19) precisa citar: MCP stdio é para cliente local, `APP_DEBUG=false` fora de dev, MCP HTTP com token como próximo passo.
- O usuário vai revisar tudo no final (antes do #21): telas do Filament (Perguntas, detalhe da transação, Contas) e o código dos cards.

## Próximo passo
- `scripts/board start 19`: README em inglês + Mermaid + tabela de evals (rodar antes as 17 perguntas no 3B para atualizar a tabela).
