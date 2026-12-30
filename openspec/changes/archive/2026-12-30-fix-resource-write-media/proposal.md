## Why

Ревизор 2612-407 (П36): `fieldsave` поля `src` при `mpc_translated_content=text` писал ключ словаря, а шаблон
выводит `src` без словаря — на странице вместо файла имя ключа. То же с размерами, вложенными медиа, ссылками
и с таблицей, записанной целиком (её тексты выводились пустыми).

## What Changes

- Процессор раскладывает значение по словарю и секции так, как его читает шаблон.
- `path` вместе с `parentField` или `idx` — отказ.
- Редактор не меняется.

## Impact

- `FieldWriter::applyLexiconToConfigValue` (только адрес с `isolate`), `Support/PageText`, `Support/MediaText`,
  `Support/SectionTemplate`, `Support/WriteAddress`.
