## Onde paramos
- Cards #1 a #17 prontos (#17 falta commit). 548 testes verdes, todos sem LLM.
- Comparações em `evals/README.md` (tabela para o README do card 19): few-shot 76%→94% no 3B e 56%→84% no 7B; perguntas 3B 47% ferramenta / 27% valor, 7B 60% / 33% com 5 timeouts (limite de 30 s por requisição, CPU).
- `qwen2.5:3b` segue padrão. `review_threshold` mantido: passam direto 36/50 com 97,2% de acerto.
- Ponto fraco: totais vão para `list_transactions`; melhorar a descrição de `sum_by_category` e medir de novo (fora do MVP se apertar).
- MCP (#14) só stdio; chat (#13) cita fontes; evals em transação desfeita.
- README (card 19) precisa citar: MCP stdio é para cliente local, `APP_DEBUG=false` fora de dev, MCP HTTP com token como próximo passo.
- Conferência visual do Filament (Perguntas, detalhe da transação) pendente com o usuário.

## Próximo passo
- `scripts/board start 18`: contas a pagar + conciliação determinística (`cuttable`: valor + data), e as perguntas de contas em aberto no eval.
