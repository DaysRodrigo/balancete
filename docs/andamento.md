## Onde paramos
- Cards #1 a #20 no GitHub (#20 virou prints de cada tela, sem GIF). Falta só o #21. 718 testes verdes (o `VectorExtensionTest` só falha com `--parallel`, por causa do nome do banco).
- Ajustes da revisão feitos e commitados em 08/12: B1, B2, B3, B4, D1, C1, U1, U2, U3, U4, U5, U6 (eval de perguntas 3B: valor certo de 35% para 41%), R1, R2, R4, A3, A4, A5. I1 e M1 decididos sem código.
- Smoke de tudo em `tests/smoke/21-review-fixes.sh`, todo verde. Os 12 smokes passaram em 08/12.
- Idioma (CLAUDE.md atualizado): pt-BR e inglês, texto em inglês no código com `__()`, tradução em `lang/pt_BR.json`, `lang/pt_BR/validation.php` (A1), erros das ferramentas fixos em inglês.
- Todas as telas migradas para `__()`; teste garante que toda chave usada existe no `pt_BR.json`. Motivos fixos gravados em inglês e traduzidos ao mostrar (`Transaction::displayReason`); o do LLM nunca é traduzido. Teste de tela: um idioma por teste (o Filament guarda o menu no processo).
- Painel abre no idioma do navegador (menu vale por cima; nos testes o `Accept-Language` falso do Symfony é zerado no `TestCase`).
- Chat responde no idioma da pergunta e copia valores no formato R$ 1.234,56 (eval 3B: valor certo 8/17, antes 7/17).
- A2: `reason` do LLM pedido em pt-BR (eval 3B few-shot igual: 94%, 36 diretas a 97,2%); README cita gravar nos dois idiomas como próximo passo. Idioma encerrado.
- Prints em `docs/screenshots/` (inglês, tema escuro). Painel em largura total; botão do modal Correct nomeado.
- Banco de dev (demo dos prints): history (150) + test.csv na "Conta principal", 8 contas (3 conciliadas), regras ifood/posto/tarifa.

## Próximo passo
- Fecho do #21: checklist de pronto, `seguranca` na revisão final e repo público.
