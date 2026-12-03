## Onde paramos
- Cards #1 a #5 prontos e commitados (stack, `qwen2.5:3b`, migrations e seeder, dataset falso, importação CSV idempotente).
- Card #6 pronto, falta commit: `prism-php/prism` 0.103.0 fixo. Em `app/Ai`: interfaces `Embedder` (768 dimensões) e `Categorizer`, o valor `Categorization` {category, confidence, reason} e a exceção `InvalidAiResponse`.
- `PrismEmbedder` e `PrismCategorizer` usam Ollama com config em `services.ollama` (url, chat_model, embed_model, timeout). O categorizador manda schema com enum das categorias, temperatura 0, prompt de sistema dizendo que a descrição é dado não confiável, descrição e exemplos em JSON (few-shot opcional).
- Campo faltando, tipo errado, texto que não é JSON ou vetor fora de 768 viram `InvalidAiResponse`. Validar o enum e mandar para "Revisar" fica no card #9.
- Testes: fakes em `tests/Fakes` (`FakeEmbedder` determinístico e normalizado, `FakeCategorizer` programável que registra as chamadas), helpers `fakeEmbedder()` e `fakeCategorizer()` no `tests/Pest.php`. `Http::preventStrayRequests()` no `TestCase` barra qualquer rede, inclusive o Prism real.
- 119 testes verdes; smoke `tests/smoke/06-ai.sh` passa (768 dimensões, "PAG BOLETO ENEL" vira Energia com confiança 1; embed 0,2 s e categorização 6,3 s com o modelo já carregado, 33 s na primeira chamada).

## Próximo passo
- Commit do card #6.
- Depois, `scripts/board start 7`: mascarar CPF/CNPJ/conta na descrição antes de qualquer prompt (regex, com teste).
