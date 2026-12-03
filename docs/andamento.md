## Onde paramos
- Cards #1 a #4 prontos e commitados (stack, `qwen2.5:3b`, migrations e seeder, gerador do dataset falso).
- Card #5 pronto, falta commit: `php artisan import:statement {arquivo} --account=` chama `App\Actions\ImportStatement`, que valida (só .csv, até 5 MB, texto UTF-8, cabeçalho `data;descricao;valor`, conta até 100 caracteres), guarda em `imports/{id}.csv` e enfileira `ParseImport`.
- Arquivo inválido é recusado inteiro (`ValidationException`, mensagens em pt-BR, sem linha em `imports`). Linha inválida conta em `rows_failed`.
- `ParseImport` lê em streaming e insere em lotes de 500 dentro de uma transação (falha não deixa linha parcial; erro só com id e número da linha). Centavos só com inteiros (`amount_cents` positivo, sinal em `direction`). Fingerprint: conta e descrição normalizadas, data, centavos com sinal e ocorrência no arquivo (#1, #2), então compras idênticas no mesmo dia ficam.
- Correções da revisão de segurança aplicadas: caracteres de controle recusados (linha, conta, nome do arquivo), `timeout` 300 abaixo do `retry_after` 360, portas só em 127.0.0.1.
- Migration nova: CHECK e default `pending` em `imports.status`. 95 testes verdes; smoke `tests/smoke/05-import.sh` passa (150 novas, depois 0 novas e 150 duplicadas, soma exata) e limpa o que criou.

## Próximo passo
- Commit do card #5 (revisão de segurança já feita e corrigida).
- Depois, `scripts/board start 6`: interfaces `Embedder`/`Categorizer` + Prism + fakes (a suíte inteira roda sem Ollama).
