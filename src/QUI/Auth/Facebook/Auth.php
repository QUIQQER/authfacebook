<?php

namespace QUI\Auth\Facebook;

use GuzzleHttp\Exception\GuzzleException;
use QUI;
use QUI\Auth\Facebook\Exception as FacebookException;
use QUI\Control;
use QUI\Database\Exception;
use QUI\ExceptionStack;
use QUI\Locale;
use QUI\Users\AbstractAuthenticator;
use QUI\Users\Auth\LoginContentSecurityPolicyProviderInterface;
use RuntimeException;
use Throwable;

use function is_string;

/**
 * Class Auth
 *
 * Authentication handler for Facebook authentication
 */
class Auth extends AbstractAuthenticator implements LoginContentSecurityPolicyProviderInterface
{
    /**
     * User that is to be authenticated
     */
    protected QUI\Interfaces\Users\User | null $User = null;

    /**
     * Auth Constructor.
     *
     * @param array<string, mixed>|int|string|QUI\Interfaces\Users\User|null $user
     */
    public function __construct(array | int | string | QUI\Interfaces\Users\User | null $user = '')
    {
        if ($user instanceof QUI\Interfaces\Users\User) {
            $this->User = $user;
            return;
        }

        if (!empty($user) && is_int($user)) {
            try {
                $this->User = QUI::getUsers()->get($user);
            } catch (\Exception) {
                $this->User = QUI::getUsers()->getNobody();
            }

            return;
        }

        if (!empty($user) && is_string($user)) {
            try {
                $this->User = QUI::getUsers()->getUserByName($user);
            } catch (\Exception) {
                $this->User = QUI::getUsers()->getNobody();
            }
        }
    }

    public function isSecondaryAuthentication(): bool
    {
        return false;
    }

    /**
     * @param null|Locale $Locale
     * @return string
     */
    public function getTitle(null | Locale $Locale = null): string
    {
        if (is_null($Locale)) {
            $Locale = QUI::getLocale();
        }

        return $Locale->get('quiqqer/authfacebook', 'authfacebook.title');
    }

    /**
     * @param null|Locale $Locale
     * @return string
     */
    public function getDescription(null | Locale $Locale = null): string
    {
        if (is_null($Locale)) {
            $Locale = QUI::getLocale();
        }

        return $Locale->get('quiqqer/authfacebook', 'authfacebook.description');
    }

    /**
     * Authenticate the user
     *
     * @param array<string, mixed>|int|string $authParams
     *
     * @throws Exception
     * @throws ExceptionStack
     * @throws QUI\Exception
     * @throws GuzzleException
     * @throws Exception
     */
    public function auth(array | int | string $authParams): bool
    {
        if (!is_array($authParams) || !isset($authParams['token'])) {
            throw new FacebookException([
                'quiqqer/authfacebook',
                'exception.auth.wrong.data'
            ], 401);
        }

        $Token = Facebook::getToken($authParams['token']);

        try {
            Facebook::validateAccessToken($Token);
        } catch (Throwable) {
            throw new FacebookException([
                'quiqqer/authfacebook',
                'exception.auth.wrong.data'
            ], 401);
        }

        $connectionProfile = Facebook::getConnectedAccountByFacebookToken($Token);

        if (empty($connectionProfile)) {
            /**
             * Check if a user with the Facebook e-mail address already exists and if so
             * automatically connect it to the QUIQQER account.
             */
            $userData = Facebook::getProfileData($Token);
            $Users = QUI::getUsers();

            if (!empty($userData['email']) && $Users->emailExists($userData['email'])) {
                try {
                    $User = $Users->getUserByMail($userData['email']);

                    Facebook::connectQuiqqerAccount($User->getUUID(), $Token, false);
                    $connectionProfile = Facebook::getConnectedAccountByFacebookToken($Token);
                } catch (\Exception $Exception) {
                    QUI\System\Log::writeException($Exception);

                    throw new FacebookException([
                        'quiqqer/authfacebook',
                        'exception.auth.no.account.connected'
                    ], 1001);
                }
            } else {
                throw new FacebookException([
                    'quiqqer/authfacebook',
                    'exception.auth.no.account.connected'
                ], 1001);
            }
        }

        if ($connectionProfile === false || !isset($connectionProfile['userId'])) {
            throw new FacebookException([
                'quiqqer/authfacebook',
                'exception.auth.no.account.connected'
            ], 1001);
        }

        // if there is no user set, Facebook is used as primary login
        // and Login user is the user connected to the facebook profile
        // used in the login process.
        if (is_null($this->User)) {
            $this->User = QUI::getUsers()->get($connectionProfile['userId']);
        }

        if (
            (string)$connectionProfile['userId'] !== (string)$this->User->getId()
            && (string)$connectionProfile['userId'] !== $this->User->getUUID()
        ) {
            throw new FacebookException([
                'quiqqer/authfacebook',
                'exception.auth.wrong.account.for.user'
            ], 401);
        }

        return true;
    }

    /**
     * Return the user object
     *
     * @return QUI\Interfaces\Users\User
     */
    public function getUser(): QUI\Interfaces\Users\User
    {
        if ($this->User === null) {
            throw new RuntimeException('Facebook authenticator user is not set.');
        }

        return $this->User;
    }

    /**
     * Return the quiqqer user id
     */
    public function getUserId(): int
    {
        $userId = $this->getUser()->getId();

        if ($userId === false) {
            throw new RuntimeException('Facebook authenticator user id is not available.');
        }

        return $userId;
    }

    public function getUserUUID(): string
    {
        return (string)$this->getUser()->getUUID();
    }

    /**
     * @return Control|null
     */
    public static function getLoginControl(): ?Control
    {
        return new QUI\Auth\Facebook\Controls\Login();
    }

    /**
     * @return array<string, list<string>>
     */
    public static function getLoginContentSecurityPolicySources(): array
    {
        return [
            'script-src' => [
                'https://connect.facebook.net/en_US/sdk.js',
                'https://connect.facebook.net/en_US/bundle/sdk.js/'
            ],
            'connect-src' => [
                'https://connect.facebook.net/app_config/json/',
                'https://www.facebook.com/fed_cm/config.json',
                'https://www.facebook.com/x/oauth/status'
            ],
            'frame-src' => [
                'https://staticxx.facebook.com/x/connect/xd_arbiter/',
                'https://www.facebook.com/x/connect/xd_arbiter/'
            ],
            'img-src' => ['https://connect.facebook.net/rsrc.php/']
        ];
    }

    /**
     * @return Control|null
     */
    public function getSettingsControl(): ?Control
    {
        return new QUI\Auth\Facebook\Controls\Settings();
    }

    /**
     * @return Control|null
     */
    public function getPasswordResetControl(): ?Control
    {
        return null;
    }

    public function getIcon(): string
    {
        return 'fa fa-brands fa-facebook';
    }
}
