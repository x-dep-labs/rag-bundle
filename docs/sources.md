# Источники знаний

Источник — всё, из чего модуль собирает базу знаний. Их два вида: сущность Doctrine, помеченная атрибутами, и сервис с интерфейсом `KnowledgeSource` для остального (файл, чужой API, выгрузка из учётной системы, запись из нескольких сущностей). Ответ ИИ строится только по фрагментам источников; чего в них нет, того модель не знает.

Ссылки вида `Класс::метод` ведут на тесты в `tests/` [репозитория модуля](https://github.com/x-dep-labs/rag-bundle); в архив пакета тесты не входят.

## Сущность с атрибутами

```php
use XDep\RagBundle\Attribute\Field;
use XDep\RagBundle\Attribute\Knowledge;

#[Knowledge('promotions', 'Акции')]
class Promotion
{
    #[Field(Field::TITLE)]
    public string $title;

    #[Field]
    public string $description;

    #[Field(label: 'Промокод')]            // в текст попадёт строкой «Промокод: …»
    public ?string $promoCode;

    #[Field(Field::VALID_UNTIL)]           // после этой даты запись перестаёт находиться
    #[Field(label: 'Действует по')]
    public ?\DateTimeImmutable $validUntil;

    #[Field(Field::PUBLISHED)]             // ложь — запись в индекс не идёт
    public bool $active;

    public string $managerNote;            // без пометки поле не читается
}
```

Правила разметки:

- **Читается только помеченное.** Поле без `#[Field]` в индекс и к модели не попадает (`EntityReaderTest::testOnlyMarkedFieldsAreRead`).
- **Ключ источника** — первый аргумент `#[Knowledge]`: постоянный, например `articles`. Он хранится в индексе, по нему работает `xdep:rag:reindex <ключ>`. Меняя ключ, вы создаёте другой источник; прежний уберёт «Пересобрать всё» (`IndexTest::testSourcesThatLeftTheProjectAreForgotten`). Допустимые ключи — в разделе «Правила длин».
- **Роли поля** задаются первым аргументом `#[Field]`. Атрибут ставится на свойство или на метод без аргументов; одно поле может играть две роли (повторите атрибут).

| Константа | Роль |
| --- | --- |
| `Field::TITLE` | Название записи. Нужно ровно одно. |
| `Field::TEXT` (по умолчанию) | Часть текста. С `label:` попадает строкой «Подпись: значение». |
| `Field::URL` | Адрес страницы записи: по нему человек откроет источник ответа. |
| `Field::VALID_FROM`, `Field::VALID_UNTIL` | Начало и конец срока действия. |
| `Field::PUBLISHED` | Можно ли отвечать по записи. Ложь — запись не индексируется: черновик, спорная, снятая с показа. |

- **Пустая запись пропускается:** без названия или без единой строки текста, а также с `PUBLISHED`, равным лжи (`EntityReaderTest::testUnpublishedAndEmptyRecordsAreNotRead`).
- **Ошибка разметки видна на странице «База знаний»** как «не индексируется» с причиной: не одно поле названия, нет полей с текстом, плохой ключ, персональные поля (`EntityReaderTest::testBrokenMarkupIsRefusedWithReason`, `testEntityWithBadKeyIsRefusedWithReason`). Источник при этом не собирается, но проект работает. Сущность с ключом, который уже занят другим источником, отвергается с причиной «ключ … уже занят другим источником».
- **Номер записи** — значение первичного ключа; у составного ключа значения склеены дефисом.

### Персональные данные: `#[Personal]`

Сущность, у которой хотя бы одно свойство помечено `#[Personal]`, не индексируется вовсе: страница покажет «не индексируется» с перечнем таких полей (`EntityReaderTest::testEntityWithPersonalFieldIsRefusedEntirely`). Данные таких сущностей человек получает только через инструмент проекта с проверкой владельца, а не из базы знаний.

Границы этой защиты:

- `#[Personal]` читается только на свойствах. Метод с `#[Field]`, который возвращает персональное значение, модуль не распознает: за методы отвечает проект.
- Пометка нужна там, где персональные поля есть. Сущность без `#[Personal]` модуль считает безопасной целиком и индексирует то, что помечено `#[Field]`.

## Срок действия

Роли `VALID_FROM` и `VALID_UNTIL` ограничивают время, когда по записи можно отвечать.

- **Срок проверяется в момент вопроса, а не при сборке индекса.** Истёкшая акция перестаёт находиться без пересборки, будущая начинает находиться сама (`SearchTest::testExpiredAndFutureRecordsAreIgnoredWithoutReindexing`).
- **Пояс — пояс приложения.** Срок приводится к часовому поясу часов модуля (сервис `clock`) при сборке индекса, поэтому значение можно заводить в любом поясе: «до 20:00 UTC» при часах приложения в UTC+3 значит 23:00 по часам приложения. Начало срока включается, конец не включается: ровно в 23:00 запись уже не действует (`IndexTest::testValidityIsComparedInTheClockTimezone`).
- **Дата без времени — включительно.** Источник на атрибутах сам превращает «до 30.11.2026» в «до начала 1 декабря» по поясу приложения, и тридцатого запись ещё отвечает (`EntityReaderTest::testOnlyMarkedFieldsAreRead`). Правило работает и для значения с временем ровно `00:00:00`: оно считается датой. Хотите закончить действие в полночь — задайте срок в `00:00:01` или сдвиньте на минуту раньше.
- **Источник `KnowledgeSource` делает это сам:** в `Record::$validUntil` он передаёт момент, с которого запись уже не действует. «До 30 ноября включительно» — это `2026-12-01 00:00:00` в поясе приложения.

## Источник из нескольких сущностей: `WatchesEntities`

Когда запись собирается из нескольких таблиц (вопрос, раздел, выбор раздела на странице), одной разметки мало. Реализуйте `KnowledgeSource` и добавьте `WatchesEntities`, чтобы модуль сам пересобирал источник, когда изменилась любая из названных сущностей:

```php
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Source\WatchesEntities;

final class HelpFaqSource implements WatchesEntities
{
    public function __construct(private readonly FaqRepository $faqs)
    {
    }

    public function key(): string
    {
        return 'help_faq';
    }

    public function label(): string
    {
        return 'Помощь';
    }

    public function watchedEntities(): array
    {
        return [Faq::class, FaqSection::class, HelpPage::class];
    }

    public function records(): iterable
    {
        foreach ($this->faqs->publishedForHelpPage() as $faq) {
            yield new Record((string) $faq->getId(), $faq->getQuestion(), $faq->getAnswer());
        }
    }
}
```

Что делает модуль:

- **Пересборка после сохранения, изменения или удаления** любой из названных сущностей через Doctrine. Учитываются и наследники названных классов (`ReindexOnChangeTest::testSubclassOfWatchedEntityCountsAndUnrelatedDoesNot`, `testUpdateAndDeleteRebuildToo`).
- **Одна пересборка на один `flush()`**, сколько бы записей в нём ни менялось; пустой `flush()` ничего не пересобирает (`ReindexOnChangeTest::testWatchedEntitiesRebuildSourceExactlyOncePerFlush`).
- **Сбой индекса правку не отменяет:** запись сохранена, сбой записан в журнал приложения, а на странице у источника — «Сбой сборки» со временем; поиск пользуется прежними фрагментами (`ReindexOnChangeTest::testIndexFailureDoesNotBreakFlush`).
- **Две одновременные пересборки** выполняются по очереди, блокировка стоит на строке источника; прежнюю версию новая не затирает (`IndexTest::testRebuildSurvivesRaceOnSourceRow` проверяет гонку на создание строки, `ParallelReindexTest::testTenParallelRebuildsLeaveOneCompleteVersion` — десять одновременных пересборок на настоящей MySQL, группа `mysql`). Своих блокировок вокруг `Index::rebuild()` ставить не нужно.

**Чего модуль не видит.** Он реагирует на сущности, попавшие в `flush()` как вставка, изменение или удаление. Не видны:

- правки одних связей «многие ко многим» без изменения самой сущности (в `onFlush` у Doctrine меняется коллекция, а не сущность). Либо измените поле самой сущности (например, дату правки), либо вызовите `Index::rebuild($source)` из своего кода, либо запустите `xdep:rag:reindex help_faq`;
- массовые запросы DQL `UPDATE`/`DELETE` и SQL в обход ORM;
- правки другой программой или руками в базе.

После таких правок нужна ручная пересборка (раздел «Массовая загрузка»).

### Образец

Источник из нескольких сущностей, который одновременно служит поставщиком сведений, пишется как класс с `WatchesEntities` (пересборку при правке сущностей делает модуль, свой слушатель Doctrine и блокировка не нужны). Два приёма стоит перенять:

- номер записи включает отпечаток редакции текста (`<id>-<хеш вопроса и ответа>`), поэтому правка текста даёт новый номер, а в сведениях ответа видна именно та редакция, которая была в индексе;
- перед ответом поставщик перечитывает опубликованные записи и отбрасывает фрагменты, которых уже нет в базе: между правкой в админке и пересборкой индекса ответ не должен опираться на снятую запись.

Эти приёмы в тестах модуля не закреплены: это совет по написанию источника.

## Источник не из Doctrine: `KnowledgeSource`

Сервис с интерфейсом `XDep\RagBundle\Source\KnowledgeSource` — три метода: `key()`, `label()` и `records()` (все записи, по которым сейчас можно отвечать; `iterable`, можно генератором). Черновики и спорные записи источник не отдаёт.

```php
use XDep\RagBundle\Source\KnowledgeSource;
use XDep\RagBundle\Source\Record;

final class PriceListSource implements KnowledgeSource
{
    public function key(): string { return 'price_list'; }

    public function label(): string { return 'Прайс-лист'; }

    public function records(): iterable
    {
        foreach ($this->loadRows() as $row) {
            yield new Record(
                id: (string) $row['code'],
                title: $row['name'],
                text: 'Цена: '.$row['price'].' ₽. '.$row['note'],
                url: 'https://example.com/prices#'.$row['code'],
                validUntil: $row['until'] ? new \DateTimeImmutable($row['until'].' +1 day') : null,
            );
        }
    }
}
```

- **Регистрация.** Сервис с этим интерфейсом при `autoconfigure: true` (так в обычном `services.yaml`) подхватывается сам. Без автоконфигурации пометьте сервис тегом `xdep_rag.source`.
- **Источник пересобирается целиком, одной транзакцией.** Поиск видит либо прежние фрагменты, либо новые, пустого индекса посередине не бывает (`IndexTest::testRebuildReplacesFragmentsOfOneSourceOnly`). Исключение из `records()` отменяет пересборку: прежние фрагменты остаются, сбой записывается и виден на странице (`IndexTest::testFailedRebuildKeepsOldFragmentsAndIsVisible`, `testFirstRebuildFailureIsRecordedToo`).
- **Запись с пустым текстом фрагментов не даёт** (`IndexTest::testTitleWordsWeighMoreAndEmptyRecordsAreSkipped`). Слово из названия весит как два слова из текста.
- **Длинный текст режется на фрагменты** до `fragment_size` знаков по абзацам, затем по предложениям, затем по словам (`SplitterTest`).
- **Когда пересобирать.** Источник не из Doctrine сам о правках не узнаёт: вызывайте `Index::rebuild($source)` в своём коде после обновления данных или запускайте `xdep:rag:reindex <ключ>` по расписанию и при деплое.

### Персональные данные в `KnowledgeSource`

Проверка `#[Personal]` действует только на сущностях с атрибутами. Что вернул `records()`, то и попадёт в индекс, в выдачу модели и в текст ответа человеку; содержимое такого источника модуль не проверяет. За отсутствие в нём персональных данных отвечает проект: не отдавайте в `Record` ни заказы и суммы клиентов, ни телефоны, ни почту. Данные клиента показывает инструмент с проверкой владельца, а не база знаний.

## Массовая загрузка

Любой `flush()` с изменённой сущностью-источником пересобирает источник целиком. Загрузка тысяч записей циклом «`persist` + `flush`» запускает тысячи пересборок. Два правильных способа:

- **Один `flush()` на всю загрузку.** Пересборка пройдёт один раз после него (`ReindexOnChangeTest::testWatchedEntitiesRebuildSourceExactlyOncePerFlush`). Если вся партия не помещается в память, грузите мимо Doctrine и пересоберите индекс командой.
- **Мимо Doctrine** (`INSERT` запросом, обмен с учётной системой), а затем одна команда:

```bash
php bin/console xdep:rag:reindex           # все источники
php bin/console xdep:rag:reindex articles  # один
```

Команда нужна и после правок в обход Doctrine, и после смены синонимов (`ReindexCommandTest::testRebuildsAllSourcesAndSucceeds`, `testOneSourceIsRebuiltAlone`). Полная пересборка заодно убирает из индекса источники, которых в проекте больше нет (`ReindexCommandTest::testSourcesThatLeftTheProjectAreForgottenOnlyByFullRebuild`).

Объём: замеры времени и памяти — в [operations.md](operations.md), «Границы объёма».

## Правила длин

Индекс хранит ключи и номера в столбцах фиксированной длины. Нарушение не молчит.

| Что | Правило | Что будет при нарушении | Тест |
| --- | --- | --- | --- |
| Ключ источника | `^[a-z0-9_]{1,64}$` | Сущность или сервис не попадает в источники; причина «ключ источника — от 1 до 64 знаков: строчные латинские буквы, цифры и «_»» видна на странице; прямая пересборка бросает исключение | `IndexTest::testSourceWithBadKeyIsNotIndexed`, `testKeyOfSixtyFourCharactersIsAccepted`, `SourcesTest::testSourceWithBadKeyIsRefusedWithReasonAndNotListed` |
| Номер записи `Record::$id` | не длиннее 64 знаков | Пересборка источника падает целиком с сообщением «Номер записи «…» длиннее 64 знаков (запись №N источника)»; N — порядковый номер записи в выдаче источника. Прежние фрагменты остаются | `IndexTest::testRecordIdTooLongFailsRebuildNamingTheRecordAndKeepsOldFragments`, `testRecordIdOfSixtyFourCharactersIsAccepted` |
| Адрес `Record::$url` | не длиннее 512 знаков | Фрагмент индексируется, но без адреса (`null`): человек не получит ссылку на источник | `IndexTest::testUrlLongerThanColumnIsStoredAsNull` |

Номер записи из составного ключа сущности (`1-5`) считается вместе с дефисами. Номер, собранный из хеша редакции (приём из раздела «Образец»: `<id>-<32 знака>`), помещается с запасом.


## Справочники проекта и инструменты

Предметных источников в модуле нет: он не знает, что продаёт проект, где его пункты выдачи и как устроены заказы. Справочник проекта — например, пункты выдачи заказов с адресами и часами работы — подключается тем же общим механизмом, что и любой источник: атрибутами `#[Knowledge]` и `#[Field]` на сущности или сервисом с `KnowledgeSource` (тег `xdep_rag.source`).

```php
#[ORM\Entity]
#[Knowledge('pickup_points', 'Пункты выдачи')]
class PickupPoint
{
    #[ORM\Column]
    #[Field(Field::TITLE)]
    public string $name = '';

    #[ORM\Column]
    #[Field(label: 'Адрес')]
    public string $address = '';

    #[ORM\Column]
    #[Field(label: 'Часы работы')]
    public string $hours = '';

    // …
}
```

**Источник, который показывает инструмент.** Если те же данные человек получает инструментом проекта (виджет со списком пунктов выдачи на карте), объявите в атрибуте инструмента ядра ключ источника:

```php
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\WidgetTool;

#[AsAiTool(
    name: 'open_pickup_points',
    title: 'Пункты выдачи',
    description: 'Адреса и часы работы пунктов выдачи заказов.',
    stage: 'Открываю список пунктов выдачи',
    guests: true,
    knowledgeSource: 'pickup_points',
)]
final class PickupPointsTool implements WidgetTool
{
    // show(Subject $subject): Widget — список пунктов выдачи для виджета
}
```

Пока навык предлагает модели этот инструмент, поиск не отдаёт фрагменты источника `pickup_points`: адреса показывает виджет, а модель получает фрагменты остальных источников. Навык без этого инструмента находит пункты выдачи в базе знаний как обычно. Ключ, которого нет среди источников, ничего не исключает (`KnowledgeGroundingTest::testSourceServedByToolIsExcludedFromSearch`, `testToolSourceOutsideTheKnowledgeBaseExcludesNothing`, `testAllSourcesServedByToolsLeaveNothingToSearch`). Как писать инструменты, описано в [расширении ядра](https://github.com/x-dep-labs/ai-bundle/blob/main/docs/extending.md).

## Словоформы в коде проекта: `WordForms`

Код проекта иногда сравнивает слова так же, как поиск: например, инструмент выбирает пункт выдачи по названию улицы, которое человек написал в другом падеже. Для этого модуль даёт публичный порт `XDep\RagBundle\Text\WordForms` с одним методом `of(string $text): array` — значимые слова текста, приведённые к основе, по порядку и с повторами.

```php
use XDep\RagBundle\Text\WordForms;

final class PickupPointFinder
{
    public function __construct(private readonly WordForms $words)
    {
    }

    public function sameStreet(string $asked, string $known): bool
    {
        return $this->words->of($asked) === $this->words->of($known);   // «Парковой улице» и «Парковая улица»
    }
}
```

- **Сервис** `xdep_rag.word_forms`, интерфейс `WordForms` — его псевдоним, поэтому порт внедряется автоматически по типу.
- **Реализация по умолчанию** — `Words` без синонимов: русские слова сводятся к основе, «ё» читается как «е», служебные слова и приветствия отбрасываются, числа и латиница остаются как есть (`WordsTest::testWordFormsBecomeOneWord`, `testServiceWordsAndGreetingsAreDropped`, `testNumbersLatinAndShortWordsStayAsTheyAre`). Словаря предметной области в модуле нет.
- **Свои формы для порта.** Проекту нужны свои правила (свой словарь сокращений, другой язык) — он объявляет свою реализацию `WordForms` и подменяет ею сервис `xdep_rag.word_forms` в `config/services.yaml`:

```yaml
services:
    xdep_rag.word_forms:
        class: App\Text\ShopWordForms
```

- **Порт не меняет индекс.** Индекс и поиск базы знаний пользуются своим разбором слов с синонимами из `xdep_rag.synonyms`; подмена `xdep_rag.word_forms` их не затрагивает. Синонимы и формы, которые основа не сводит, для поиска задаются в настройках ([operations.md](operations.md), «Настройки»).
