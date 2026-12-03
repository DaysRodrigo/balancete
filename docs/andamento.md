## Onde paramos
- Card #1 pronto, falta commit: Docker Compose (app PHP 8.4.28, pgvector 0.8.7-pg17, redis 8.8.4, ollama 0.40.19), Laravel 12.75 e Pest 4.7.
- `docker compose up` do zero instala dependências, cria `.env`, roda migrations (inclui extensão `vector`) e sobe em `localhost:8000`.
- Testes rodam no Postgres, banco `balancete_testing` (3 verdes). Smoke: `bash tests/smoke/01-stack.sh`.

## Próximo passo
- `scripts/board start 2`: teste de velocidade do Ollama, 3B vs 7B, e escolha do modelo de chat.
