# Участие в разработке

Спасибо, что хотите помочь. Правила общие с `x-dep/ai-bundle`: [docs/bundle-development.md](https://github.com/x-dep-labs/ai-bundle/blob/main/docs/bundle-development.md) — принципы модулей, типичные ошибки разработчиков бандлов Symfony и проверка, которая не даёт каждую из них допустить.

Границы модуля, обязанности приложения и практики работы с контрактом описаны в [руководстве разработчика](docs/development.md).

## Рабочее место

Нужны PHP 8.4+, Composer, `make` и Docker (Docker — только для `make smoke` и `make gitleaks`).

```bash
git clone https://github.com/x-dep-labs/rag-bundle.git
cd rag-bundle
make install tools   # зависимости пакета и инструменты QA (tools/qa)
make qa              # то же, что проверяет CI
```

`x-dep/ai-bundle` ставится с Packagist. Если правите оба модуля сразу, положите рабочую копию `ai-bundle` рядом (`../ai-bundle`): `make install` сам соберёт `composer.dev.json` с path-репозиторием (`tools/dev-composer.php`), и правки ядра будут видны без выпуска версии.

## Что запускать

| Когда | Команда |
| --- | --- |
| Правка одного класса | `vendor/bin/phpunit --filter ИмяТеста` |
| Перед коммитом | `make qa` |
| Правка индекса, SQL, миграции | `make test-mysql` с `XDEP_TEST_MYSQL_URL=mysql://user:pass@host:3306/db` |
| Правка установки, конфигурации, маршрутов | `make smoke SYMFONY=7.4` и `make smoke SYMFONY=8.1` |
| Перед выпуском версии | `make release-check` |

Обычный набор `make test` работает с локальной SQLite без сети и запущенного приложения. Пропущенный тест, предупреждение и депрекация считаются провалом. Без соседнего клона AI задайте `AI_BUNDLE_FROM=packagist` перед `make smoke` или `make release-check`.

Для согласованного изменения контракта регенерируйте `tests/fixtures/contract.txt` командой `XDEP_UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --filter ModuleContractTest` и проверьте diff. Список `public-api.txt` ведётся вручную. Изменения контракта опишите в CHANGELOG.md и UPGRADE.md. Если версия требует новой версии `x-dep/ai-bundle`, она выходит после неё.

## Pull request

Один PR — одна причина изменения. Шаблон PR содержит чек-лист ревью. О найденной уязвимости пишите не в issue, а по [SECURITY.md](SECURITY.md).
