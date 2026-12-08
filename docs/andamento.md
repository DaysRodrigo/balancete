## Onde paramos
- Cards #1 a #19 no GitHub. #20 (GIF) em In Progress, mas a ordem é: ajustes da revisão, GIF, fecho do #21. 715 testes verdes (o `VectorExtensionTest` só falha com `--parallel`, por causa do nome do banco).
- Ajustes da revisão feitos e commitados em 08/12: B1, B2, B3, B4, D1, C1, U1, U2, U3, U4, U5, U6 (eval de perguntas 3B: valor certo de 35% para 41%), R1, R2, R4, A3, A4, A5. I1 e M1 decididos sem código.
- Smoke de tudo em `tests/smoke/21-review-fixes.sh`. Única falha esperada: `docs/demo.gif` ainda não existe (#20).
- Idioma decidido (CLAUDE.md atualizado): pt-BR (padrão) e inglês, texto em inglês no código com `__()`, tradução em `lang/pt_BR.json`, troca no menu do usuário (sessão). Estrutura pronta: `SetLocale`, rota `/locale/{locale}`, `lang/pt_BR/validation.php` (A1), erros das ferramentas fixos em inglês.
- Idioma, telas Transações, Importações (+ `ImportStatement`) Contas (+ `ReconcileBills`), Regras e Perguntas migradas (todas as telas) para `__()` (`lang/pt_BR.json` criado; teste garante que toda chave usada existe nele). Motivos fixos gravados em inglês e traduzidos ao mostrar (`Transaction::displayReason`); o do LLM nunca é traduzido. Teste de tela: um idioma por teste (o Filament guarda o menu no processo). Linhas antigas do banco de dev mantêm "Confirmado pelo usuário".
- Painel abre no idioma do navegador (menu vale por cima; nos testes o `Accept-Language` falso do Symfony é zerado no `TestCase`).
- Chat responde no idioma da pergunta e copia valores no formato R$ 1.234,56 (eval 3B: valor certo 8/17, antes 7/17).
- Banco de dev: history recarregado (1 importação, 150/150/0/0), contas "Histórico (evals)" e "Teste", regra "posto ipiranga".

## Próximo passo
- A2: `reason` do LLM fixo em pt-BR no prompt (escrito na fila, sem navegador), `eval:categorize --fewshot=on`; README: gravar nos dois idiomas como próximo passo.
- Depois: GIF (#20) e fecho do #21.
