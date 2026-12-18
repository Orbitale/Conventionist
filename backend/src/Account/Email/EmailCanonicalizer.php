<?php

declare(strict_types=1);

namespace App\Account\Email;

/**
 * Forme canonique unique des adresses e-mail (SEC-23) : espaces retirés, normalisation NFKC,
 * partie locale en minuscules et en ASCII imprimable seulement, domaine en minuscules et en
 * punycode, 254 caractères au plus. Toute adresse est stockée et comparée sous cette forme.
 */
final class EmailCanonicalizer
{
    public const int MAX_LENGTH = 254;

    /**
     * @throws InvalidEmail
     */
    public static function canonicalize(string $input): string
    {
        $normalized = \Normalizer::normalize($input, \Normalizer::FORM_KC);
        if (!\is_string($normalized)) {
            throw new InvalidEmail('Adresse mal encodée.');
        }
        $email = (string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $normalized);

        $at = strrpos($email, '@');
        if (false === $at || 0 === $at || $at === \strlen($email) - 1) {
            throw new InvalidEmail('Adresse sans partie locale ou sans domaine.');
        }

        $local = strtolower(substr($email, 0, $at));
        if (1 !== preg_match('/^[\x21-\x7E]+$/', $local) || str_contains($local, '@')) {
            throw new InvalidEmail('Partie locale hors ASCII imprimable.');
        }

        $domain = idn_to_ascii(mb_strtolower(substr($email, $at + 1)), \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);
        if (false === $domain || '' === $domain) {
            throw new InvalidEmail('Domaine invalide.');
        }

        $canonical = $local.'@'.strtolower($domain);
        if (\strlen($canonical) > self::MAX_LENGTH || false === filter_var($canonical, \FILTER_VALIDATE_EMAIL)) {
            throw new InvalidEmail('Adresse invalide.');
        }

        return $canonical;
    }

    public static function tryCanonicalize(string $input): ?string
    {
        try {
            return self::canonicalize($input);
        } catch (InvalidEmail) {
            return null;
        }
    }
}
