## Onde paramos
- Cards #1 a #3 prontos e commitados: stack Docker, modelo `qwen2.5:3b`, migrations das 7 tabelas e `CategorySeeder` (11 categorias).
- Card #4 pronto, falta commit: `php artisan dataset:generate` (`--seed=2026`, `--output=evals/dataset`), Faker pt_BR com seed fixa, mesmo seed gera arquivos idênticos byte a byte. Valores por modelo de descrição (Uber/99 de R$ 15 a 90, estorno de tarifa de R$ 5 a 70).
- Gerou `evals/dataset/history.csv` (150) e `test.csv` (50), formato `data;descricao;valor;categoria`, julho a dezembro de 2026, valores formatados só com inteiros.
- Contas mensais (aluguel, energia, telecom, tarifa pacote, DAS) uma vez por mês; 20 linhas com CPF/CNPJ falsos para o mascaramento do card #7.
- Uma única linha de prompt injection, só no `test.csv`, rotulada "Outras despesas".
- `CategorySeeder::CATEGORIES` virou pública e é a fonte única das categorias. Split estratificado: as 11 categorias aparecem no teste e no histórico. 33 testes verdes.

## Próximo passo
- `scripts/board start 5`: importação de CSV em fila com fingerprint (mesmo arquivo 2x = 0 duplicadas, centavos exatos, CSV inválido rejeitado). Ignora a coluna `categoria`.
- Depois do card #5: revisão do agente `seguranca`.
