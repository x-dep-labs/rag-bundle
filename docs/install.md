# Установка x-dep/rag-bundle с нуля

Документ ведёт от пустого проекта Symfony до страницы «База знаний» с первым источником и пересобранным индексом. Шаги проверены: `tools/consumer-smoke` в репозитории модуля (`make smoke`) ставит пакет в чистый `symfony/skeleton` и выполняет их буквально — источник `articles`, пересборка, страница с состоянием «Собран».

`x-dep/rag-bundle` работает только вместе с [`x-dep/ai-bundle`](https://github.com/x-dep-labs/ai-bundle): для ядра он поставщик сведений с ключом `knowledge`, а страницы «Базы знаний» живут в меню настроек ИИ и используют его оформление. Версии ставятся парой: rag 2.x требует ai `^2.0` ([UPGRADE.md](../UPGRADE.md)). Шлюз, ключ провайдера, бюджет и навыки описаны в [установке ядра](https://github.com/x-dep-labs/ai-bundle/blob/main/docs/install.md); здесь ровно столько настройки ядра, сколько нужно, чтобы база знаний заработала.

## Что нужно

- PHP 8.4 или новее с расширениями `ctype`, `filter`, `mbstring`; Composer 2.
- Symfony 7.4 или 8.1+, Doctrine ORM 3.5+ (DBAL 4).
- MySQL 8.0 или 8.4. SQLite — только для тестов и пробной установки: на ней идут тесты модуля и `tools/consumer-smoke`. PostgreSQL не поддерживается: миграция ядра останавливается с объяснением.

## 1. Пакет

```bash
composer create-project symfony/skeleton:"7.4.*" shop    # или "8.1.*"
cd shop
composer require x-dep/rag-bundle
```

Composer поставит и `x-dep/ai-bundle`, и всё, что нужно модулям: Doctrine ORM с миграциями, Security, Twig. Если проект уже есть, первую команду пропустите.

Тесты модуля в пакет не входят (`tests/` исключён из архива). Чтобы их запустить, клонируйте репозиторий: [github.com/x-dep-labs/rag-bundle](https://github.com/x-dep-labs/rag-bundle), затем `make install` и `make test`.

## 2. Регистрация бандлов

Flex при установке сам дописывает оба бандла в `config/bundles.php`:

```php
XDep\AiBundle\XDepAiBundle::class => ['all' => true],
XDep\RagBundle\XDepRagBundle::class => ['all' => true],
```

Проект без Flex добавляет эти две строки вручную. Порядок значения не имеет. Путь к миграциям модуля бандл сам добавляет в `doctrine_migrations`; правок в `config/packages/doctrine_migrations.yaml` не нужно.

## 3. ИИ-ядро и навык с базой знаний

Минимальная конфигурация, при которой ядро запускается и навык отвечает по базе знаний:

```yaml
# config/packages/xdep_ai.yaml
xdep_ai:
    # Ключ и адрес провайдера — как в установке ядра. Пока их нет, шлюз отказывает в вызове (no_key), а не падает.
    api_key: '%env(default::trim:file:XDEP_AI_KEY_FILE)%'
    models:
        demo-model:
            title: Демонстрационная модель
            roles: [chat]
            input_price: 30
            output_price: 160
    # Бюджет закрыт, пока не задан: без него вызовы отклоняются с причиной budget_not_set.
    budget:
        day_rub: 100
        week_rub: 400
        month_rub: 1200
    skills:
        consultant:
            title: Консультант
            model: demo-model
            prompt: Ты — помощник магазина. Отвечай коротко и по делу.
            fallback: Сейчас я не могу ответить. Попробуйте, пожалуйста, чуть позже.
            grounding: [knowledge]     # ключ поставщика сведений: базу знаний даёт этот модуль
            handoff: Передаю ваш вопрос специалисту — он ответит здесь же, в чате.
```

Модель, цены и бюджет подставьте свои. Базу знаний к навыку подключает одна строка: `grounding: [knowledge]`. Навык с такой настройкой отвечает только по найденным фрагментам, а если ответа в них нет, передаёт вопрос специалисту (`handoff`). Поставщик из этого модуля проверяет `KnowledgeGroundingTest::testFindsEvidenceInAllSourcesAndKeepsTheirOrigin`.

Настройки самого модуля необязательны: у всех ключей есть умолчания (`fragment_size` 600, `fragments_per_turn` 4, `synonyms` пусто, `gaps.retention_days` 90). Они описаны в [operations.md](operations.md), раздел «Настройки».

## 4. Маршруты и права

Страницы «Базы знаний» подключаются рядом со страницами настроек ИИ, под тем же префиксом. Если маршруты ядра у вас уже подключены, блок `xdep_ai_admin` не повторяйте: добавьте только `xdep_rag_admin`.

```yaml
# config/routes/xdep.yaml
xdep_ai_admin:
    resource: '@XDepAiBundle/config/routes.php'
    prefix: /admin/ai
xdep_rag_admin:
    resource: '@XDepRagBundle/config/routes.php'
    prefix: /admin/ai
```

Префикс выбирает проект, но у обоих модулей он должен быть одинаковым: раздел «База знаний» встаёт в меню настроек ИИ рядом с остальными. Появятся четыре адреса:

| Маршрут | Адрес | Методы |
| --- | --- | --- |
| `xdep_rag_admin_knowledge` | `/admin/ai/knowledge` | GET, POST (проверка поиска) |
| `xdep_rag_admin_reindex` | `/admin/ai/knowledge/reindex` | POST |
| `xdep_rag_admin_gaps` | `/admin/ai/knowledge/gaps` | GET |
| `xdep_rag_admin_gaps_cleanup` | `/admin/ai/knowledge/gaps/cleanup` | POST |

Страницы открыты роли ядра `ROLE_XDEP_AI_ADMIN` (имя меняется ключом `xdep_ai.admin_role`). Кто получает роль, решает проект. Если у вас уже есть администраторы с ролью `ROLE_ADMIN`, достаточно иерархии ролей:

```yaml
# config/packages/security.yaml
security:
    role_hierarchy:
        ROLE_ADMIN: [ROLE_XDEP_AI_ADMIN]
    access_control:
        - { path: ^/admin, roles: ROLE_ADMIN }
```

Вход (провайдер пользователей и межсетевой экран) модуль не приносит: в пустом проекте его настраивают по [установке ядра](https://github.com/x-dep-labs/ai-bundle/blob/main/docs/install.md) — там же пример входа `http_basic` с пользователем в памяти и хешем пароля. Формы страниц проверяют CSRF-токен, поэтому нужны сессия и `csrf_protection` во `framework`.

Что проверяют тесты модуля, перебирая все маршруты: без входа каждый отвечает 401 (при `http_basic`), без роли — 403, изменяющий запрос без верного токена — 403 и ничего не меняет (`AdminSecurityTest::testEveryRouteRequiresLogin`, `testEveryRouteRequiresTheModuleRole`, `testEveryChangingRouteRefusesWithoutCsrfTokenAndChangesNothing`).

## 5. База и миграции

Подключение к базе задаётся в `.env.local` (в Git он не попадает):

```bash
echo 'DATABASE_URL="mysql://пользователь:пароль@127.0.0.1:3306/app?serverVersion=8.0&charset=utf8mb4"' > .env.local
```

Для пробной установки на SQLite: `DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"`. Затем:

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

Команда применяет миграции обоих модулей и создаёт таблицы `xdep_ai_*` и `xdep_rag_fragment`, `xdep_rag_source`, `xdep_rag_gap`. Таблицы модуля лежат в соединении Doctrine по умолчанию; ключа `connection` у модуля нет (`ConfigKeysTest::testConnectionKeyIsNotAnOption`). Откат, повторное применение и «владеет только своими таблицами» проверяет `ModuleContractTest::testP8MigrationsAreReversibleAndOwnOnlyPrefixedTables`, на настоящей MySQL — `MigrationTest::testUpDownUpLeavesExactlyTheMigrationSchema` (группа `mysql`).

**Своя миграция проекта.** Миграции модулей лежат в пакетах, и `doctrine:migrations:diff` без аргументов может предложить записать новую миграцию в пространство имён пакета, то есть в `vendor/x-dep/...`. Всегда указывайте пространство проекта:

```bash
php bin/console doctrine:migrations:diff --namespace=DoctrineMigrations --no-interaction
```

(пространство имён задано в `config/packages/doctrine_migrations.yaml`; у Flex-проекта это `DoctrineMigrations`.) Таблицы модуля Doctrine знает: сразу после миграций модулей `diff` сообщает «No changes detected» и не предлагает их удалить (`ModuleTablesTest::testRepeatedEventsDescribeEachSchemaOnce`; это же проверяет `tools/consumer-smoke`).

## 6. Первый источник

Источник знаний — сущность проекта, помеченная атрибутами. Минимальный пример:

```php
<?php
// src/Entity/Article.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use XDep\RagBundle\Attribute\Field;
use XDep\RagBundle\Attribute\Knowledge;

#[ORM\Entity]
#[Knowledge('articles', 'Статьи')]
class Article
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Field(Field::TITLE)]
    public string $title = '';

    #[ORM\Column(type: 'text')]
    #[Field]
    public string $body = '';
}
```

Создайте таблицу сущности миграцией проекта и примените её:

```bash
php bin/console doctrine:migrations:diff --namespace=DoctrineMigrations --no-interaction
php bin/console doctrine:migrations:migrate --no-interaction
```

Правила разметки, роли полей, срок действия и источники не из Doctrine — в [sources.md](sources.md).

## 7. Первая пересборка индекса

Запись, сохранённая через Doctrine, попадает в индекс сама. Всё, что было в базе до установки модуля, и всё, что загружено в обход Doctrine, индексируется командой. Для пробы добавьте статью запросом и пересоберите:

```bash
php bin/console dbal:run-sql "INSERT INTO article (title, body) VALUES ('Гарантийный ремонт', 'Ремонт по гарантии занимает до двух недель.')"
php bin/console xdep:rag:reindex            # все источники
php bin/console xdep:rag:reindex articles   # один
```

Вывод: `articles: записей 1, фрагментов 1.` Код возврата 0, если собрались все названные источники; если хоть один не собрался, код 1 и строка `источник: не пересобран — причина`, остальные источники всё равно пересобираются (`ReindexCommandTest::testRebuildsAllSourcesAndSucceeds`, `testFailedSourceGivesFailureCodeButOthersAreRebuilt`). Неизвестный ключ — код 1 и список известных (`testUnknownSourceKeyIsFailureAndListsKnownOnes`).

Включите эту команду в деплой — после `doctrine:migrations:migrate` ([operations.md](operations.md), «Деплой»).

## 8. Проверка

**Командой.** `php bin/console debug:router | grep xdep_rag` показывает четыре маршрута из шага 4; `php bin/console xdep:rag:reindex` возвращает 0.

**На странице.** Откройте `/admin/ai/knowledge` под пользователем с ролью `ROLE_XDEP_AI_ADMIN`:

1. В таблице источников у «Статьи» (`articles`) указаны число записей и фрагментов, время последней сборки и состояние «Собран». Остальные состояния описаны в [operations.md](operations.md), «Состояния источника».
2. В блоке «Проверка поиска» введите вопрос так, как его задал бы человек, например «сколько длится ремонт по гарантии». Вопрос отправляется формой (POST с токеном): ссылка с `?q=` ничего не ищет (`AdminControllerTest::testSearchProbeAnswersPostWithToken`, `testSearchProbeFindsNothingOnGet`). Модель при этом не вызывается: страница показывает фрагменты, которые модель получила бы на такой вопрос, с весами и совпавшими словами.
3. Страница «Вопросы без ответа» (`/admin/ai/knowledge/gaps`) пуста, пока никто не задал вопрос, на который базы не хватило.

Если источник не появился в таблице, раскройте «Источники, которые не удалось подключить»: разметка сущности отвергнута, причина написана прямо там (`EntityReaderTest::testBrokenMarkupIsRefusedWithReason`, `testEntityWithPersonalFieldIsRefusedEntirely`).

## Расхождения установки, которые уже случались

- **Миграция проекта легла в `vendor/`.** `doctrine:migrations:diff` без `--namespace` (шаг 5).
- **Страница отвечает 403.** У пользователя нет `ROLE_XDEP_AI_ADMIN`, а не «модуль сломан» (шаг 4).
- **Вызовы ядра отклоняются с `budget_not_set`.** Бюджет не задан: задайте `xdep_ai.budget` или предел на странице «Общее» (шаг 3).
- **Вызовы ядра отклоняются с `no_key`.** Нет ключа или адреса провайдера — см. установку ядра.
