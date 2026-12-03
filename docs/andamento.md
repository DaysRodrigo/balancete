## Onde paramos
- Cards #1 a #7 prontos e commitados (stack, migrations e seeder, dataset falso, importação idempotente, `Embedder`/`Categorizer` com fakes, mascaramento de CPF/CNPJ/conta).
- Card #8 pronto, falta commit: camada 1, regras exatas de categoria.
- `Transaction::normalizeDescription()` é a única normalização (ascii, minúsculas, espaços); usada pelo `ParseImport` e pelo `CategoryRule`.
- `CategoryRule` grava o padrão já normalizado e recusa padrão com menos de 3 caracteres (`InvalidArgumentException`).
- Casamento por `position(pattern in descrição)` no Postgres: substring literal, `%` e `_` não são curinga. O padrão mais longo vence; empate fica com o menor id.
- `App\Actions\CategorizeTransaction`: com regra grava `rule`, confiança 1 e "Rule #id", sem chamar o LLM; sem regra chama o `Categorizer` uma vez e grava `llm`.
- Caminho do LLM mínimo: categoria desconhecida fica com `category_id` nulo (o card #9 trata a recusa). Sem regras de fábrica.
- 175 testes verdes (22 novos). Sem smoke: nada novo no ambiente real.

## Próximo passo
- Commit do card #8.
- Depois, `scripts/board start 9`: camada 2, embedding + 5 vizinhos (pgvector) + LLM com saída estruturada e enum, recusa fora do enum.
- Revisão de segurança depois do card #9.
