## Onde paramos
- Cards #1 a #13 commitados. Card #14 (MCP) pronto, falta commit. 483 testes verdes, todos sem LLM; pint limpo.
- `laravel/mcp` 1.3.0 fixo. Servidor local `balancete` só por stdio (`routes/ai.php`, `Mcp::local`); nenhuma rota HTTP.
- `App\Mcp\BalanceteServer` expõe só ferramentas (sem resources nem prompts): um `App\Mcp\ToolAdapter` por ferramenta de `app/Tools`, com o mesmo nome, descrição e schema, anotado read-only, idempotente e não destrutivo.
- Erro estruturado da ferramenta volta como `isError` com o mesmo JSON (`error`, `details`, `valid_options`); exceção vira erro genérico, com log só da classe. Sem log em `llm_calls`.
- Limite de 20 linhas extraído para `App\Support\RowCap`, usado pelo chat e pelo MCP.
- Smoke `tests/smoke/14-mcp.sh` verde (JSON-RPC por stdio, sem LLM).
- Conectar no Claude Code: `claude mcp add balancete -- docker compose -f <caminho absoluto>/docker-compose.yml exec -T app php artisan mcp:start balancete`.

## Próximo passo
- Commitar o #14 (com o ok do usuário) e rodar a revisão de segurança do card 14.
- README: MCP por HTTP com token fica como próximo passo.
- Depois, o próximo card do quadro.
