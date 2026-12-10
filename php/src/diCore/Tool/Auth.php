<?php
/**
 * Created by PhpStorm.
 * User: dimaninc
 * Date: 31.10.2017
 * Time: 20:17
 */

namespace diCore\Tool;

use diCore\Data\Config;
use diCore\Data\Types;
use diCore\Entity\User\Model as User;
use diCore\Entity\UserSession\Model as UserSession;
use diCore\Traits\BasicCreate;

class Auth
{
    use BasicCreate;

    const COOKIE_PROVIDER = \diCookie::class;

    // post request
    const SOURCE_POST = 1;
    // stored cookies
    const SOURCE_COOKIE = 2;
    // php session
    const SOURCE_SESSION = 3;
    // stored in cookies or received in headers user_session token
    const SOURCE_USER_SESSION = 4;

    const CLEAR_USER_ID_COOKIE_ON_SIGN_OUT = true;

    const COOKIE_LIFE_TIME_REMEMBERED = '+2 weeks';
    const COOKIE_LIFE_TIME_GUEST = '+30 min';

    const COOKIE_PATH = '/';

    const COOKIE_USER_ID = 'auth_user_id';
    const COOKIE_SECRET = 'auth_secret';
    const COOKIE_REMEMBER = 'auth_remember';

    // new way of auth using user_session
    const HEADER_TOKEN = 'auth_token';

    const POST_LOGIN_FIELD = 'vm_login';
    const POST_PASSWORD_FIELD = 'vm_password';
    const POST_REMEMBER_FIELD = 'vm_remember';

    const TEMPLATE_VAR_PREFIX = 'LOGGED_IN_';

    const USER_MODEL_TYPE = Types::user;

    const SESSION_USER_ID_FIELD = 'user_id';

    /**
     * Set to false, if only user token auth should be used
     */
    const USE_PHP_SESSION = true;
    /**
     * Set to false, if cookies should not be used
     */
    const USE_COOKIES = true;
    /**
     * Set to false, if headers should not be used
     */
    const USE_HEADERS = true;
    /**
     * If true, token can also be passed as static::HEADER_TOKEN get param
     */
    const LOOK_FOR_HEADERS_IN_GET_PARAMS = true;

    /**
     * Экземпляры по конкретному классу авторизации.
     *
     * Static-свойство одно на всю иерархию, а классов авторизации в одном
     * процессе два: сайтовая (наследник этого класса) и админская
     * (diAdminUser с USER_MODEL_TYPE = admin). С общим полем побеждал тот,
     * кого создали последним, — админский воркер из initAdmin() подменял
     * собой Auth::i(), и getUserModel() отдавал модель админа вместо модели
     * пользователя. Ключ — разрешённый дочерний класс, поэтому
     * diCore\Tool\Auth::i() и Auth::i() проекта остаются одним объектом.
     *
     * @var static[]
     */
    private static $instances = [];

    /**
     * static::class => разрешённый дочерний класс. getChildClass() перебирает
     * пространства имён с class_exists на каждый вызов i(), а вызывают его
     * часто. BasicCreate::getClass() для этого не годится: его кэш общий на
     * всю иерархию и первый же вызов зафиксировал бы один класс для обеих
     * авторизаций.
     *
     * @var string[]
     */
    private static $resolvedClasses = [];

    /** @var User */
    private $user;
    /** @var UserSession */
    private $userSession;
    /** @var int */
    private $authSource;
    /** @var integer|null */
    private $errorCode = null;
    /**
     * A token from the header: checked on every request, kept out of the PHP
     * session. A GET token (a link into a webview, a mail) is a one-off and
     * goes into the session like a password sign-in.
     * @var bool
     */
    private $headerTokenSignIn = false;
    /** @var \FastTemplate */
    private $tpl;
    /** @var bool */
    private $redirectAllowed = true;
    /**
     * Ids of superusers
     * @var array
     */
    protected static $superUsers = [];

    public function __construct($redirectAllowed = true)
    {
        \diSession::start();

        $this->user = \diModel::create(static::USER_MODEL_TYPE);

        $this->setRedirectAllowed($redirectAllowed)
            ->authUsingSession()
            ->authUsingCookies()
            ->authUsingHeaders()
            ->authUsingPost()
            ->storeSession()
            ->storeCookies()
            ->redirectIfNeeded();

        self::$instances[self::instanceKey(static::class)] = $this;
    }

    public static function getSuperUserIds()
    {
        return static::$superUsers;
    }

    /**
     * @return static
     */
    public static function create($redirectAllowed = true)
    {
        return static::basicCreate($redirectAllowed);
    }

    /**
     * @return static
     */
    public static function i()
    {
        $key = self::instanceKey(static::class);

        if (empty(self::$instances[$key])) {
            // Конструктор регистрируется сам, но по классу созданного
            // объекта — присваиваем и здесь, чтобы ключ вызова тоже вёл
            // на него, даже если разрешение класса разойдётся с ним.
            self::$instances[$key] = static::create();
        }

        return self::$instances[$key];
    }

    /**
     * Ключ экземпляра: разрешённый дочерний класс в нижнем регистре
     * (getChildClass() собирает имя через camelize и может вернуть его в
     * другом регистре, а ключи массива регистрозависимы).
     */
    private static function instanceKey(string $class): string
    {
        if (!isset(self::$resolvedClasses[$class])) {
            self::$resolvedClasses[$class] = strtolower(
                \diLib::getChildClass($class)
            );
        }

        return self::$resolvedClasses[$class];
    }

    public static function isFirstVisit()
    {
        if (\diRequest::cookie(static::COOKIE_USER_ID) || self::i()->authorized()) {
            return false;
        }

        return true;
    }

    public function getUserModel()
    {
        return $this->user;
    }

    public function getUserSession()
    {
        return $this->userSession ?: UserSession::create();
    }

    public function authorized()
    {
        return $this->reallyAuthorized();
    }

    public function reallyAuthorized()
    {
        return $this->getUserModel()->exists() && $this->getUserModel()->active();
    }

    protected function setErrorCode($code)
    {
        $this->errorCode = $code;

        return $this;
    }

    public function getErrorCode()
    {
        return $this->errorCode;
    }

    public function getUserId()
    {
        return $this->getUserModel()->getId();
    }

    public function isSuperUser()
    {
        return in_array($this->getUserId(), self::getSuperUserIds());
    }

    public function isRedirectAllowed()
    {
        return $this->redirectAllowed;
    }

    public function setRedirectAllowed($redirectAllowed)
    {
        $this->redirectAllowed = $redirectAllowed;

        return $this;
    }

    public function logout()
    {
        return $this->clearCookies()
            ->clearSession()
            ->clearUserSession();
    }

    /**
     * @param bool $forced forceAuthorize(): its user is written whatever signed
     *                     the request in, a token included
     */
    private function storeSession(bool $forced = false)
    {
        if ($this->reallyAuthorized()) {
            if ($this->userSessionCreationNeeded()) {
                $this->userSession = UserSession::fastCreate(
                    $this->getUserModel()
                )->save();
            }

            // a token sign-in stays out of the PHP session: see authorize()
            if ($forced || !$this->headerTokenSignIn) {
                $_SESSION[static::SESSION_USER_ID_FIELD] = $this->getUserId();
            }
        } else {
            $this->clearSession()->clearUserSession();
        }

        return $this;
    }

    private function clearSession()
    {
        unset($_SESSION[static::SESSION_USER_ID_FIELD]);

        return $this;
    }

    private function clearUserSession()
    {
        if (Config::isUserSessionUsed()) {
            $this->getUserSession()->hardDestroy();
        }

        return $this;
    }

    protected function getDomainForCookie()
    {
        /** @var \diCookie $className */
        $className = static::COOKIE_PROVIDER;

        return $className::getDomainForAll();
    }

    protected function rememberUser()
    {
        return \diRequest::post(static::POST_REMEMBER_FIELD, '') ||
            \diCookie::get(static::COOKIE_REMEMBER);
    }

    protected function needToStoreCookies($force = false)
    {
        return $force ||
            in_array($this->authSource, [self::SOURCE_POST, self::SOURCE_COOKIE]);
    }

    protected function setCookie(
        $name,
        $value = null,
        $date = null,
        $path = null,
        $domain = null
    ) {
        $options = [
            'expire' => $date,
            'path' => $path ?: static::COOKIE_PATH,
            'domain' => $domain ?: $this->getDomainForCookie(),
        ];

        // with the user id it signs in for weeks without a session, so script must
        // not read it: one XSS would be a takeover. Only the secret – JS may read
        // COOKIE_REMEMBER as its «signed in» flag
        if ($name === static::COOKIE_SECRET) {
            $options['httpOnly'] = true;
        }

        /** @var \diCookie $className */
        $className = static::COOKIE_PROVIDER;
        $className::set($name, $value, $options);

        return $this;
    }

    protected function removeCookie($name, $path = null, $domain = null)
    {
        /** @var \diCookie $className */
        $className = static::COOKIE_PROVIDER;
        $className::remove(
            $name,
            $path ?: static::COOKIE_PATH,
            $domain ?: $this->getDomainForCookie()
        );

        return $this;
    }

    protected function storeCookies($remember = false)
    {
        if ($this->reallyAuthorized() && $this->needToStoreCookies($remember)) {
            $cookieTime = strtotime(
                $this->rememberUser() || $remember
                    ? static::COOKIE_LIFE_TIME_REMEMBERED
                    : static::COOKIE_LIFE_TIME_GUEST
            );

            $id = $this->getUserId();
            // the user model's class, not the base one: it decides md5 or bcrypt, and the
            // check in isPasswordOk() goes through it too
            $model = $this->getUserModel();
            $secret = $model::hash($model->getPassword(), 'cookie', 'db');

            // no password, or a bcrypt model without the cookie key – such a cookie
            // wouldn't be accepted anyway
            if (!$secret) {
                return $this;
            }

            $this->setCookie(static::COOKIE_USER_ID, $id, $cookieTime)->setCookie(
                static::COOKIE_SECRET,
                $secret,
                $cookieTime
            );

            if ($this->rememberUser() || $remember) {
                $this->setCookie(static::COOKIE_REMEMBER, 1, $cookieTime);
            }
        }

        return $this;
    }

    protected function clearCookies()
    {
        $this->removeCookie(static::COOKIE_SECRET)->removeCookie(
            static::COOKIE_REMEMBER
        );

        if (static::CLEAR_USER_ID_COOKIE_ON_SIGN_OUT) {
            $this->removeCookie(static::COOKIE_USER_ID);
        }

        return $this;
    }

    protected static function fetchUserModel($id)
    {
        return \diModel::create(static::USER_MODEL_TYPE, $id);
    }

    // todo: check activated status
    private function authorize($id, $passwordHash, $source = self::SOURCE_POST)
    {
        if ($this->authorized()) {
            return false;
        }

        if ($source === self::SOURCE_USER_SESSION) {
            $this->userSession = UserSession::fastRestore($id);

            if (!$this->userSession->exists()) {
                return false;
            }

            $this->user = $this->userSession->getUser();
            $this->userSession->updateSeenAt()->save();
            $passwordOk = true;
        } else {
            $this->user = static::fetchUserModel($id);
            $sourceStr = $source === self::SOURCE_POST ? 'raw' : 'cookie';
            $passwordOk = $this->getUserModel()->isPasswordOk(
                $passwordHash,
                $sourceStr
            );
        }

        if (
            $this->getUserModel()->exists() &&
            $this->getUserModel()->active() &&
            $passwordOk
        ) {
            if ($source === self::SOURCE_POST) {
                $this->getUserModel()->upgradePasswordHash($passwordHash);
            }

            // a header token is checked on every request and never written
            // into the PHP session: a planted id has nothing to capture, and an
            // app that ignores the new X-Session would rotate on every request
            if (!$this->headerTokenSignIn) {
                // before storeSession(), so the user lands only in the new
                // session (regenerate() destroys the old record)
                $this->rotateSessionId();
                $this->storeSession();
            }

            return true;
        }

        $this->getUserModel()->destroy();

        return false;
    }

    public function forceAuthorize(\diBaseUserModel $user, $storeCookies = false)
    {
        $this->user = $user;
        $this->rotateSessionId();

        $this->storeSession(true)->storeCookies($storeCookies);

        return $this;
    }

    /**
     * Sign-in under an id the client chose or someone planted must not leave
     * that id signed in. Rows keyed on the old id are handed over by
     * onSessionIdChanged(); a failure there costs the rows, never the sign-in.
     */
    protected function rotateSessionId(): void
    {
        // the PHP session signs nobody in: a planted id gains nothing, and a
        // cookie/token sign-in on every request would rotate on every request
        if (!static::USE_PHP_SESSION) {
            return;
        }

        $session = $this->sessionClass();

        // an id PHP generated in this request was planted by nobody
        if (!$session::idFromClient()) {
            return;
        }

        $oldId = (string) $session::id();

        if (!$session::regenerate()) {
            return;
        }

        try {
            $this->onSessionIdChanged($oldId, (string) $session::id());
        } catch (\Throwable $e) {
            Logger::getInstance()->log(
                sprintf(
                    'Rows not moved to the new session id: %s: %s at %s:%d',
                    get_class($e),
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ),
                'Auth'
            );
        }
    }

    /**
     * Through getClass(), like diSession's own methods: a project subclass may
     * override how the id is read or brought by the client.
     *
     * @return class-string<\diSession>
     */
    protected function sessionClass(): string
    {
        return \diSession::getClass();
    }

    /**
     * Moves what is keyed on the session id to the new one. The core moves its
     * cart; a project overrides this (calling parent) for its own rows, those
     * keyed on diSession::shortIntId() (shortIntIdOf($oldId) → shortIntIdOf
     * ($newId)) or shortId() included: both change with the id.
     *
     * Usually called from the constructor (a POST or cookie sign-in): take the
     * user from $this (getUserId()), never Auth::i() – the instance is
     * registered only after the constructor, so i() builds a new one, which
     * signs in again and recurses until the stack overflows; the catch in
     * rotateSessionId() does not stop that.
     */
    protected function onSessionIdChanged(string $oldId, string $newId): void
    {
        if ($oldId === '' || $oldId === $newId) {
            return;
        }

        \diCore\Entity\Cart\Model::moveSession($oldId, $newId);
    }

    protected function updateAuthorizedUserData()
    {
        if ($this->authorized()) {
            $this->getUserModel()
                ->setValidationNeeded(false)
                ->setLastVisitDate(\diDateTime::sqlFormat())
                ->setIp(ip2bin())
                ->save()
                ->setValidationNeeded(true);
        }

        return $this;
    }

    private function authUsingSession()
    {
        if (!static::USE_PHP_SESSION) {
            return $this;
        }

        // todo: add setting of user id type: int or string
        $id = \diRequest::session(static::SESSION_USER_ID_FIELD, 0);

        if ($id) {
            $this->user = \diModel::create(static::USER_MODEL_TYPE, $id, 'id');
        }

        if ($this->authorized()) {
            $this->authSource = self::SOURCE_SESSION;

            $this->updateAuthorizedUserData();
        } else {
            $this->getUserModel()->destroy();
        }

        return $this;
    }

    private function authUsingCookies()
    {
        if ($this->authorized() || !static::USE_COOKIES) {
            return $this;
        }

        $id = (int) \diCookie::get(static::COOKIE_USER_ID);
        $password = \diCookie::get(static::COOKIE_SECRET);

        if ($this->authorize($id, $password, self::SOURCE_COOKIE)) {
            $this->authSource = self::SOURCE_COOKIE;

            $this->updateAuthorizedUserData();
        }

        return $this;
    }

    private function authUsingHeaders()
    {
        if ($this->authorized() || !static::USE_HEADERS) {
            return $this;
        }

        $token = \diRequest::header(static::HEADER_TOKEN);
        // read by authorize() and storeSession(); a GET token is not one
        $this->headerTokenSignIn = (bool) $token;

        if (!$token && static::LOOK_FOR_HEADERS_IN_GET_PARAMS) {
            $token = \diRequest::get(static::HEADER_TOKEN);
        }

        if ($token && $this->authorize($token, null, self::SOURCE_USER_SESSION)) {
            $this->authSource = self::SOURCE_USER_SESSION;

            $this->updateAuthorizedUserData();
        } else {
            // a refused token must not keep a later POST sign-in out of the session
            $this->headerTokenSignIn = false;
        }

        return $this;
    }

    private function authUsingPost()
    {
        if ($this->authorized()) {
            return $this;
        }

        $login = \diRequest::postExt(static::POST_LOGIN_FIELD);
        $password = \diRequest::postExt(static::POST_PASSWORD_FIELD);

        // `login[]=x` / `password[]=x` is malformed input: refused before the
        // hooks (which take a string), so it spends no attempt
        if (!$login || !$password || !is_scalar($login) || !is_scalar($password)) {
            return $this;
        }

        $login = (string) $login;

        // any POST carrying these fields signs in, not only the login action
        if (!$this->isPasswordAttemptAllowed($login)) {
            return $this;
        }

        if ($this->authorize($login, $password)) {
            $this->authSource = self::SOURCE_POST;

            $this->updateAuthorizedUserData();
            $this->onPasswordAttemptSucceeded($login);
        } else {
            $this->onPasswordAttemptFailed($login);
        }

        return $this;
    }

    /**
     * A project's limit on password guessing; a refused attempt is answered
     * exactly like a wrong password, so the limit is no account oracle. A
     * refused attempt does not reach onPasswordAttemptFailed(): a sliding
     * window that counts refusals too counts them here.
     *
     * Called from the constructor, like the other two hooks: use $this, never
     * Auth::i() – the instance is registered only after the constructor, so
     * i() builds a new one, which signs in again and recurses until the stack
     * overflows.
     *
     * $login is exactly what was typed: normalising it (case, spaces) is the
     * project's job, or `User@x` and `user@x` count as two separate budgets.
     *
     * The admin panel signs in through diAdminUser, which extends this class,
     * not the project's Auth: a limit overridden only there leaves
     * admin_login/admin_password unlimited. Override the hooks in the project's
     * diAdminUser subclass too: diAdminUser::create() finds it as
     * <Namespace>\admin_user or a global diCustomAdminUser
     * (diLib::getChildClass()).
     */
    protected function isPasswordAttemptAllowed(string $login): bool
    {
        return true;
    }

    /**
     * @see isPasswordAttemptAllowed() for $login
     */
    protected function onPasswordAttemptFailed(string $login): void
    {
    }

    /**
     * Resets a "N failures in a row" counter. Only a POST password sign-in gets
     * here, unlike updateAuthorizedUserData(), which also runs for session and
     * cookie sign-ins.
     *
     * @see isPasswordAttemptAllowed() for $login
     */
    protected function onPasswordAttemptSucceeded(string $login): void
    {
    }

    private function redirectIfNeeded()
    {
        if ($this->isRedirectAllowed() && $this->redirectNeeded()) {
            header('Location: ' . \diRequest::requestUri());

            die();
        }

        return $this;
    }

    protected function redirectNeeded()
    {
        return in_array($this->authSource, [self::SOURCE_POST]); //, self::SOURCE_COOKIE
    }

    protected function createTokenOnSignUp()
    {
        return false;
    }

    protected function isAuthSourceSuitableForUserTokenCreation()
    {
        if ($this->authSource == self::SOURCE_POST) {
            return true;
        }

        // sign-up case
        if ($this->authSource === null) {
            return $this->createTokenOnSignUp();
        }

        return false;
    }

    protected function userSessionCreationNeeded()
    {
        return Config::isUserSessionUsed() &&
            $this->isAuthSourceSuitableForUserTokenCreation() &&
            !$this->getUserSession()->exists();
    }

    /** @deprecated  */
    public function assignTemplateVariables(\FastTemplate $tpl)
    {
        $this->tpl = $tpl;

        $tpl->assign(
            $this->getUserModel()->getTemplateVarsExtended(),
            static::TEMPLATE_VAR_PREFIX
        )->assign(
            [
                'BOOLEAN' => $this->authorized() ? 'true' : 'false',
            ],
            static::TEMPLATE_VAR_PREFIX
        );

        if ($this->authorized()) {
            if ($tpl->exists('user_panel')) {
                $tpl->process('LOGIN_PANEL', 'user_panel');
            }
        } else {
            $tpl->exists('auth_panel') && $tpl->process('LOGIN_PANEL', 'auth_panel');
            $tpl->exists('auth_popup') && $tpl->process('LOGIN_POPUP', 'auth_popup');
        }

        return $this;
    }

    public function assignTwig(\diTwig $twig, $clearTpl = true)
    {
        $twig->assign([
            'authUser' => $this->getUserModel(),
        ]);

        if (!$this->tpl) {
            return $this;
        }

        $twig->importFromFastTemplate(
            $this->tpl,
            ['login_panel', 'login_popup'],
            $clearTpl
        );

        return $this;
    }

    public static function getLogoutHref($back = null)
    {
        if (!$back) {
            $back = \diRequest::requestUri() ?? '';
        }

        $back = urlencode($back);

        return \diLib::getWorkerPath('auth', 'logout') . "?back=$back";
    }
}
