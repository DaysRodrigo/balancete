## Onde paramos
- Cards #1 a #20 no GitHub (#20 virou prints de cada tela, sem GIF). #21 em In Progress. 718 testes verdes (o `VectorExtensionTest` só falha com `--parallel`, por causa do nome do banco).
- Ajustes da revisão feitos e commitados em 08/12: B1, B2, B3, B4, D1, C1, U1, U2, U3, U4, U5, U6 (eval de perguntas 3B: valor certo de 35% para 41%), R1, R2, R4, A3, A4, A5. I1 e M1 decididos sem código.
- Smoke de tudo em `tests/smoke/21-review-fixes.sh`, todo verde. Os 12 smokes passaram em 08/12.
- Idioma: pt-BR e inglês, todas as telas com `__()` e `lang/pt_BR.json` (teste garante as chaves), validação em pt-BR (A1), erros das ferramentas em inglês. Motivos fixos gravados em inglês e traduzidos ao mostrar; o do LLM nunca. Teste de tela: um idioma por teste.
- Painel abre no idioma do navegador (menu vale por cima; nos testes o `Accept-Language` falso do Symfony é zerado no `TestCase`).
- Chat responde no idioma da pergunta e copia valores no formato R$ 1.234,56 (eval 3B: valor certo 8/17, antes 7/17).
- A2: `reason` do LLM pedido em pt-BR (eval 3B few-shot igual: 94%, 36 diretas a 97,2%); README cita gravar nos dois idiomas como próximo passo. Idioma encerrado.
- Prints em `docs/screenshots/` (inglês, tema escuro). Painel em largura total; botão do modal Correct nomeado.
- Larastan nível 5 + dead-code-detector: 0 erros (nenhuma API inventada; 2 mortos e 3 pontos corrigidos). `seguranca` final: pode publicar; CPF/CNPJ válidos tirados dos testes (teste barra novos), issue #20 sem "portfolio"; aceitos: números antigos no histórico e nomes dos arquivos privados citados.
- Banco de dev (demo dos prints): history (150) + test.csv na "Conta principal", 8 contas (3 conciliadas), regras ifood/posto/tarifa.

## Próximo passo
- Horas para o `Time-spent` do #21: ~3,75h de ajustes e idioma em 08/12 (madrugada ~2,25h, tarde ~1,5h) + a revisão do usuário (partes 0-7, sem registro: perguntar). O #20 ficou com 0,5h (só os prints).
- Resto do #21: `seguranca` na revisão final, checklist de pronto e repo público.
