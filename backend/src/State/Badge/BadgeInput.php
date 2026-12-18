<?php

declare(strict_types=1);

namespace App\State\Badge;

use App\ApiResource\Badge\AddBadgeEntriesInput;
use App\Domain\Badge\BadgeLimits;
use App\Domain\Badge\BadgeText;
use App\Domain\Badge\CsvReader;
use App\Domain\Badge\CsvRejected;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Textes et fichiers reçus : nettoyés, puis refusés (422) avant toute écriture.
 */
final class BadgeInput
{
    private const string FILE = 'file';

    /**
     * Texte obligatoire d'une ligne ; un texte fait d'espaces invisibles est vide.
     */
    public static function text(string $property, string $value): string
    {
        $text = self::checked($property, $value) ?? Violations::fail([$property => 'name.blank']);

        return $text;
    }

    public static function optional(string $property, ?string $value): ?string
    {
        return self::checked($property, $value);
    }

    /**
     * @return list<array{name: string, secondaryLine: string|null}>
     */
    public static function rows(AddBadgeEntriesInput $input): array
    {
        $rows = [];
        foreach ($input->entries as $index => $entry) {
            $rows[] = [
                'name' => self::text(\sprintf('entries[%d].name', $index), $entry->name),
                'secondaryLine' => self::optional(\sprintf('entries[%d].secondaryLine', $index), $entry->secondaryLine),
            ];
        }

        return $rows;
    }

    /**
     * Lignes d'un CSV, tout ou rien : à la moindre erreur, rien n'est importé et le rapport donne
     * chaque ligne en cause (100 au plus, `errorCount` : le total).
     *
     * @return list<array{name: string, secondaryLine: string|null}>
     */
    public static function csv(Request $request): array
    {
        $upload = $request->files->get(self::FILE);
        if (!$upload instanceof UploadedFile || !$upload->isValid()) {
            $tooLarge = $upload instanceof UploadedFile
                ? \in_array($upload->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)
                // Au-delà de `post_max_size`, PHP vide la requête.
                : 0 === $request->files->count() && (int) $request->headers->get('Content-Length', '0') > BadgeLimits::CSV_BYTES;
            Violations::fail([self::FILE => $tooLarge ? CsvRejected::TOO_LARGE : 'file.missing']);
        }
        if ($upload->getSize() > BadgeLimits::CSV_BYTES) {
            Violations::fail([self::FILE => CsvRejected::TOO_LARGE]);
        }
        try {
            $list = CsvReader::read($upload->getContent());
        } catch (CsvRejected $rejected) {
            Violations::fail([self::FILE => $rejected->violationCode]);
        }
        if ([] !== $list->errors) {
            $violations = array_map(static fn (array $error): array => [
                'propertyPath' => \sprintf('%s.lines[%d]%s', self::FILE, $error['line'], null === $error['column'] ? '' : '.'.$error['column']),
                'message' => $error['code'],
                'code' => $error['code'],
                'line' => $error['line'],
            ], \array_slice($list->errors, 0, BadgeLimits::CSV_REPORTED_ERRORS));

            throw new ApiProblemException(422, 'validation_failed', 'Données invalides.', ['violations' => $violations, 'errorCount' => \count($list->errors)]);
        }

        return $list->rows;
    }

    private static function checked(string $property, ?string $value): ?string
    {
        if (BadgeText::isForbidden($value)) {
            Violations::fail([$property => 'name.forbidden']);
        }

        return BadgeText::optional($value);
    }
}
