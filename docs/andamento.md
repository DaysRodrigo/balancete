## Onde paramos
- Cards #1 a #10 commitados. Card #11 pronto, falta commit.
- Filament 5.12.4 em `/admin`, pt-BR (`APP_LOCALE=pt_BR`). Login só com usuário criado por `php artisan make:filament-user`; nenhum usuário nem senha no repo.
- Importações: lista com contadores e envio de CSV que chama `ImportStatement` (mesmas mensagens de erro no formulário). Sem editar nem apagar.
- Transações: abas Revisar (`needsReview()`) e Todas, valor formatado de centavos com inteiros, filtros por categoria e origem.
- Confirmar e Corrigir (qualquer categoria) chamam `Transaction::labelByUser()`: origem `user`, confiança 1, e a transação vira exemplo para o LLM.
- `CategoryRule::shouldSuggestFor()`: 3 rótulos `user` com a mesma descrição normalizada e categoria, sem regra que cubra, mostram "Criar regra?" com botão que abre o formulário de regra já preenchido.
- Descrição e motivo sempre como texto escapado (teste com `<script>`).
- 272 testes verdes. Smoke `tests/smoke/11-filament.sh` passa; a parte visual fica com o usuário (passos no fim do script).

## Próximo passo
- Commit do card #11 (com o ok do usuário) e revisão visual pelos passos do smoke.
- Dia 3: `scripts/board start 12`, as 4 ferramentas de consulta como classes, com parâmetros validados.
