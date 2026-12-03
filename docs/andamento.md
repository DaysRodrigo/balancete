## Onde paramos
- Cards #1 a #6 prontos e commitados (stack, `qwen2.5:3b`, migrations e seeder, dataset falso, importação CSV idempotente, `Embedder`/`Categorizer` com Prism e fakes).
- Card #7 pronto, falta commit: `App\Ai\SensitiveDataMasker` troca CPF por `[CPF]`, CNPJ por `[CNPJ]` (com ou sem pontuação, CNPJ antes do CPF) e o número de agência/conta por `[AGENCIA]`/`[CONTA]`, mantendo o rótulo (AG, AGÊNCIA, CC, C/C, CONTA, CONTA CORRENTE; sem diferença de caixa).
- Fronteira de dígito: 12, 13 ou 15+ dígitos seguidos não são mascarados; valores, datas, números curtos e "DE AGUIAR" ficam intactos. Texto com UTF-8 inválido passa por `mb_scrub` antes.
- Aplicado dentro de `PrismCategorizer` (descrição e cada exemplo) e `PrismEmbedder`, por injeção no construtor. O banco guarda o original (`description_raw`).
- E-mail e telefone (chaves PIX) fora do escopo; viram card futuro.
- 153 testes verdes (34 novos, inclusive as 20 linhas do dataset com CPF/CNPJ). Sem smoke: nada novo no ambiente real.

## Próximo passo
- Commit do card #7.
- Depois, `scripts/board start 8`: camada 1, regras exatas de categoria.
