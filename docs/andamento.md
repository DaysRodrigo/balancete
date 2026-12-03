## Onde paramos
- Cards #1 a #12 commitados (último: `218931c`). Card #13 pronto com as correções da revisão de segurança, falta commit. 470 testes verdes, todos sem LLM; pint limpo.
- Chat (#13): `App\Ai\AskQuestion` (Prism, 4 ferramentas, máx. 4 passos, 512 tokens/passo, `num_ctx` 8192, timeout por requisição = min(`OLLAMA_CHAT_TIMEOUT`, 120/4) = 30 s, então no máximo 120 s por pergunta; listas para o modelo com até 20 linhas; ferramenta inventada pelo modelo é ignorada).
- `App\Ai\Answer::unverifiedAmounts()`: todo "R$ x" do texto precisa existir num `formatted`/`*_formatted` das ferramentas (centavos, valor absoluto); senão a página mostra "Valor não confere com a fonte" e o comando imprime `Amount not in source`.
- Ferramentas: descrições e contrapartes passam por `App\Ai\UntrustedText` (máscara, corte em 80, `[descrição suspeita]` com os marcadores do card 9); `open_bills` mascara a contraparte.
- Página "Perguntas": `$answer` com `#[Locked]`, botão desabilitado durante a pergunta. Smoke `tests/smoke/13-chat.sh` verde contra o Ollama a frio (aquecimento + `OLLAMA_KEEP_ALIVE=30m`).

## Próximo passo
- Conferir a página "Perguntas" na tela e commitar o #13 (com o ok do usuário).
- Depois, card #14 (MCP) reutilizando as 4 ferramentas.
