# Инструкции для агента

Репозиторий — два пакета: `migxpageconfigurator` (mpc) и `mpcvisualeditor` (mpcVE). Основная ветка — `v2.0.0`.

## Спецификации: OpenSpec

Требования — `openspec/specs/<capability>/spec.md`. Правка поведения оформляется как change в
`openspec/changes/<id>/` (`proposal.md`, `tasks.md`, дельты) и перед мержем архивируется
(`openspec archive <id> --yes`). Проверка: `openspec validate --all --strict --no-interactive`.
Описаны только затронутые части mpcVE; остальное добавляется по мере доработки.

## Проверки

- `php tests/mpcvisualeditor/run.php` — модульные проверки mpcVE без MODX и сети, PHP 7.4–8.4.
- Код совместим с PHP 7.4.
- Подробности исправлений безопасности в репозиторий, changelog и коммиты не пишутся.
