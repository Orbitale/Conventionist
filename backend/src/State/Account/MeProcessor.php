<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Deletion\AccountDeletion;
use App\Account\Export\AccountDataExport;
use App\Account\Instance\InstanceSettingsStore;
use App\Account\Password\PasswordManager;
use App\Account\Profile\EmailChange;
use App\ApiResource\Account\Input\NewEmailInput;
use App\ApiResource\Account\Input\NewPasswordInput;
use App\ApiResource\Account\Input\UpdateMeInput;
use App\ApiResource\Account\Me;
use App\ApiResource\Account\MyData;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @implements ProcessorInterface<object, Me|MyData|null>
 */
final readonly class MeProcessor implements ProcessorInterface
{
    public function __construct(
        private CurrentSession $current,
        private MeProvider $meProvider,
        private EmailChange $emailChange,
        private PasswordManager $passwords,
        private AccountDeletion $deletion,
        private AccountDataExport $dataExport,
        private InstanceSettingsStore $settings,
        private EntityManagerInterface $em,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Me|MyData|null
    {
        $user = $this->current->requireUser();

        switch ($operation->getName()) {
            case 'me_update':
                \assert($data instanceof UpdateMeInput);
                if ($data->version !== $user->getVersion()) {
                    throw ApiProblemException::conflict('stale_object', 'L\'objet a changé : rechargez-le.', ['currentVersion' => $user->getVersion()]);
                }
                if (!\in_array($data->locale, $this->settings->locales(), true)) {
                    throw new ApiProblemException(422, 'locale.unsupported', 'Langue non proposée par cette instance.', ['violations' => [['propertyPath' => 'locale', 'code' => 'locale.unsupported', 'message' => 'locale.unsupported']]]);
                }
                $user->setDisplayName(trim($data->displayName));
                $user->setLocale($data->locale);
                $this->em->flush();

                return $this->meProvider->view($user);

            case 'me_change_email':
                \assert($data instanceof NewEmailInput);
                $this->emailChange->request($user, $data->email);

                return null;

            case 'me_change_password':
                \assert($data instanceof NewPasswordInput);
                $this->passwords->change($user, $data->password, $this->current->requireSession());

                return null;

            case 'me_delete':
                $this->deletion->delete($user);

                return null;

            case 'me_data_export':
                return new MyData($this->dataExport->export($user));
        }

        throw new \LogicException(\sprintf('Opération non gérée : %s', (string) $operation->getName()));
    }
}
