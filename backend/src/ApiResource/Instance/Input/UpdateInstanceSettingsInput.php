<?php

declare(strict_types=1);

namespace App\ApiResource\Instance\Input;

use App\Security\Validation\EmailAddress;
use App\Security\Validation\PlainName;
use Symfony\Component\Validator\Constraints as Assert;

final class UpdateInstanceSettingsInput
{
    #[Assert\NotBlank]
    #[PlainName]
    public string $name = '';

    #[EmailAddress]
    public ?string $contactEmail = null;

    #[Assert\NotBlank]
    #[Assert\Length(max: 5)]
    public string $defaultLocale = '';

    /** Texte mis en forme (SEC-08), 10 000 caractères au plus. */
    #[Assert\Length(max: 10000)]
    public string $legalNotice = '';

    /** Texte mis en forme (SEC-08), 10 000 caractères au plus. */
    #[Assert\Length(max: 10000)]
    public string $privacyPolicy = '';

    #[Assert\NotNull]
    public ?bool $registrationOpen = null;

    #[Assert\NotNull]
    public ?bool $serviceWorkerEnabled = null;

    /** Version lue (verrou optimiste, FS RT-04). */
    #[Assert\NotNull]
    #[Assert\PositiveOrZero]
    public ?int $version = null;
}
