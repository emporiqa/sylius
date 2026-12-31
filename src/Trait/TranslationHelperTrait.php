<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Trait;

use Doctrine\Common\Collections\Collection;

trait TranslationHelperTrait
{
    /**
     * Finds the translation of the given locale, else the first one in the
     * same language (e.g. "en" or "en_GB" for "en_US").
     *
     * @return object|null The translation object, or null if none found
     */
    private function findTranslationForLocale(Collection $translations, string $locale): ?object
    {
        $shortLocale = substr($locale, 0, 2);
        $sameLanguage = null;

        foreach ($translations as $translation) {
            if (!method_exists($translation, 'getLocale')) {
                continue;
            }

            $translationLocale = $translation->getLocale();

            if ($translationLocale === $locale) {
                return $translation;
            }
            if ($translationLocale === $shortLocale || str_starts_with($translationLocale, $shortLocale . '_')) {
                $sameLanguage ??= $translation;
            }
        }

        return $sameLanguage;
    }
}
