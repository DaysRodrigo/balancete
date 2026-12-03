## Onde paramos
- Cards #1 a #11 commitados. Card #12 pronto, falta commit.
- `app/Tools`: `SumByCategory`, `ListTransactions`, `TopCounterparties`, `OpenBills`, cada uma com `name()`, `description()`, `parameters()` (schema em array, enums de categoria e direção) e `handle(array)`.
- Validação no trait `ValidatesArguments`: parâmetro desconhecido, tipo errado, data inválida, `from` > `to`, período acima de 366 dias, categoria fora da lista, valor com mais de 2 casas e limites voltam como erro estruturado (`error`, `details`, `valid_options`), nunca exceção.
- Categoria aceita sem acento e sem caixa; total por categoria é líquido do ponto de vista do tipo; sem categoria vira "Sem categoria".
- Contraparte extraída na consulta (`TopCounterparties::counterpartyOf`): tira prefixos e CPF/CNPJ. `list_transactions` devolve descrição mascarada.
- `App\Support\Money`: formatação "R$ 1.234,56" e reais para centavos com bcmath, agora usado também pelo Filament e pelo gerador do dataset.
- `bills.status` com CHECK open | paid, padrão open; model `Bill`. `open_bills` lista até 50, com contagem e total de todas.
- 403 testes verdes, todos sem LLM; somas conferidas contra o `history.csv`.

## Próximo passo
- Commit do card #12 (com o ok do usuário).
- `scripts/board start 13`: chat com tool calling sobre as 4 ferramentas, resposta citando os ids das transações.
- Depois do #13, revisão do agente `seguranca`.
