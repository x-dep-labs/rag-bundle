<?php

declare(strict_types=1);

namespace XDep\RagBundle\Text;

use Wamania\Snowball\Stemmer\Stemmer;
use Wamania\Snowball\StemmerFactory;

/**
 * Превращает текст в слова для поиска: одна и та же обработка для записей базы знаний и для вопроса человека.
 *
 * Русские слова приводятся к основе, поэтому «изменении» и «изменение» — одно слово. Служебные слова
 * отбрасываются. Синонимы из настроек сводятся к первому слову своей группы.
 *
 * @internal разбор слов — устройство модуля, проект его не вызывает
 */
final class Words implements WordForms
{
    /** Слова, которые встречаются в любом вопросе и ничего не говорят о его теме. */
    private const string STOP = 'а без бы был была были было быть в вам вас ведь во вот все всего всех вы где да даже для до его ее если есть еще же за '
        .'здесь и из или им их к как какая какие какой какую когда кто куда ли либо мне может можно мой моя мы на над надо нам нас не него нее нет ни них но ну о об '
        .'он она они оно от по под при про с сам свой себе себя со так также такой там то того тоже той только том тот тут ты у уже чего чем что чтобы эта эти это этого '
        .'этой этом этот эту я подскажите скажите пожалуйста здравствуйте добрый спасибо привет хочу нужно очень сколько такое будет делать';

    /** С какой длины слова считаются родственными по общему началу: «измен» и «изменен». */
    public const int KIN_FROM = 4;

    private readonly Stemmer $stemmer;
    /** @var array<string, true> */
    private readonly array $stop;
    /** @var array<string, string> точная форма слова → главное слово группы */
    private array $forms = [];
    /** @var array<string, string> основа слова → основа главного слова группы */
    private array $stems = [];
    /** @var array<string, string> */
    private array $memo = [];
    private readonly string $signature;

    /**
     * @param list<list<string>> $synonyms группы слов с одним смыслом; первое слово группы — главное.
     *                                     Сюда же идут формы, которые не сводятся к общей основе: «e-mail» и «email»
     */
    public function __construct(array $synonyms = [])
    {
        $this->stemmer = StemmerFactory::create('ru');
        $this->stop = array_fill_keys(explode(' ', self::STOP), true);
        $this->signature = md5(self::STOP.'|'.json_encode($synonyms, \JSON_UNESCAPED_UNICODE));

        foreach ($synonyms as $group) {
            $words = array_values(array_filter(array_map(self::normalize(...), $group), static fn (string $w): bool => '' !== $w));
            if (\count($words) < 2) {
                continue;
            }
            $main = $words[0];
            $mainStem = $this->stem($main);
            foreach ($words as $word) {
                $this->forms[$word] = $main;
                $stem = $this->stem($word);
                // Слишком короткая основа совпала бы с чужими словами и с предлогами.
                if (mb_strlen($stem) >= 3) {
                    $this->stems[$stem] = $mainStem;
                }
            }
        }
    }

    /**
     * Слова текста по порядку, с повторами.
     *
     * @return list<string>
     */
    public function of(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', self::normalize($text), $found);
        $words = [];
        foreach ($found[0] as $word) {
            if (isset($this->stop[$word]) || (1 === mb_strlen($word) && !ctype_digit($word))) {
                continue;
            }
            $words[] = $this->memo[$word] ??= $this->word($word);
        }

        return $words;
    }

    /**
     * Отпечаток правил обработки слов. Индекс, собранный с другим отпечатком, искать будет хуже:
     * слова вопроса и слова записей приводятся к разному виду.
     */
    public function signature(): string
    {
        return $this->signature;
    }

    private function word(string $word): string
    {
        $stem = $this->stem($this->forms[$word] ?? $word);
        if (isset($this->stems[$stem])) {
            return $this->stems[$stem];
        }
        // Основа у разных форм одного слова бывает разной: «транзит» даёт «транз», а «транзита» — «транзит».
        // Поэтому слово относится к группе и тогда, когда его основа начинается так же, как основа слова из группы.
        if (mb_strlen($stem) >= self::KIN_FROM) {
            foreach ($this->stems as $known => $main) {
                $known = (string) $known;
                if (mb_strlen($known) >= self::KIN_FROM && (str_starts_with($stem, $known) || str_starts_with($known, $stem))) {
                    return $main;
                }
            }
        }

        return $stem;
    }

    private function stem(string $word): string
    {
        // Основа нужна только русским словам. Числа, латиница и короткие слова остаются как есть.
        if (mb_strlen($word) < 4 || 1 !== preg_match('/^[а-я]+$/u', $word)) {
            return $word;
        }

        return $this->stemmer->stem($word);
    }

    private static function normalize(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower(trim($text)));
    }
}
