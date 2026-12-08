# Balancete: conciliação financeira com IA para pequena empresa

MVP de 5 dias. Plano, escopo, modelo de dados e cards vivem em `docs/briefing.md` (privado, fora do git). Em caso de dúvida, ele é a fonte de verdade. Mudança de decisão vai nele, curta, nunca em documento novo.

## Stack
PHP 8.4 + Laravel 12 · PostgreSQL 17 + pgvector · Redis + Laravel Queues · Prism (Ollama por padrão) · `laravel/mcp` · Filament · Pest. 100% em Docker: nada de PHP, Composer ou Node no host, tudo via `docker compose exec`. Versões fixas, imagens com tag (nunca `latest`).

Princípio: **regra onde dá, LLM onde precisa.** Conciliação e somas são determinísticas; o LLM só categoriza texto ambíguo e escolhe ferramentas.

## Agentes
- `construtor` (`.claude/agents/construtor.md`): implementa um card, TDD com Pest.
- `seguranca` (`.claude/agents/seguranca.md`): revisão read-only depois dos cards 5, 9, 13, 14 e 21.

## Quadro (GitHub Project "Balancete MVP")
- `scripts/board start N`: card #N vai para "In Progress". Toda sessão começa por aqui.
- `scripts/board status`: quadro, ritmo real (horas reais ÷ estimadas) e data prevista do MVP.
- O commit que fecha o card leva no corpo:
  ```
  Closes #N
  Time-spent: 2.5h
  ```
  O hook `.githooks/post-commit` grava as horas no card; no push, o GitHub fecha a issue e o card vai para "Done".
- Se a data prevista passar do dia 7, use os cards `cuttable` antes de cortar testes ou qualidade.

## Regras de trabalho
- **Uma unidade por sessão = um card.** Nunca "o sistema inteiro".
- **TDD com Pest:** teste falho primeiro, menor implementação, depois refactor. O LLM é sempre falso nos testes; a suíte nunca depende do Ollama.
- **Sem overengineering:** a menor estrutura que resolve o card. Únicas abstrações previstas: `Embedder` e `Categorizer`.
- **Verificação por comando:** card que mexe com o ambiente real (importação, fila, Ollama, MCP) deixa um smoke test em `tests/smoke/<card>-<assunto>.sh`, que o usuário roda com `! bash <script>`. Cada linha mostra o que testou, a resposta obtida e a esperada. Na tela fica só o que é visual.
- **Decisão de produto antes de código:** mudar modelo de dados, escopo ou tratamento de dado sensível vira proposta em texto; só é feito depois do ok do usuário.
- **Dados e segurança:** só dados falsos; mascarar CPF/CNPJ/conta antes de qualquer prompt; texto do extrato é entrada não confiável; o LLM nunca gera SQL; nenhum segredo versionado; nenhum dado pessoal nem prompt inteiro em log; valores em centavos (`bigint`), nunca float.
- **Idiomas:** código, commits, issues e README em inglês. Interface em pt-BR e inglês: abre no idioma do navegador (senão `APP_LOCALE`, pt-BR) e troca no menu do usuário (sessão, vale por cima do navegador): textos em inglês no código com `__()`, tradução em `lang/pt_BR.json`. Sem pacote de tradução. O que vai para o LLM (prompts, ferramentas) fica em inglês.
- **Commit:** pequeno, por card. Conventional Commits em inglês, assunto curto no imperativo, corpo só com o "porquê" não óbvio, mais `Closes #N` e `Time-spent: Xh` no commit que fecha o card (pergunte as horas ao usuário). Sem `Co-Authored-By` nem atribuição de IA. Deixe pronto e sugira a mensagem: **o commit só acontece com o ok do usuário.**
- **Andamento:** ao fim de cada card, atualize `docs/andamento.md` in-place: só "Onde paramos" e "Próximo passo", no máximo 15 linhas.
- **Arquivos locais:** Arquivos de `.git/info/exclude` (detalhes em `CLAUDE.local.md`) nunca entram no git nem são citados em arquivo versionado, issue ou commit.
