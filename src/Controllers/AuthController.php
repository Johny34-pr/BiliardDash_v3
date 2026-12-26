<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppException;
use App\Core\Database;
use App\Core\Session;
use App\Services\AuthService;
use App\Services\CompetitionService;
use App\Services\EmailService;
use App\Services\PasswordResetService;
use App\Services\RememberMeService;
use App\Services\ValidationService;

/**
 * Publikus felhasználói fiókok: regisztráció, belépés, kilépés,
 * valamint a felhasználó által rögzített nevezések kezelése.
 *
 * Az admin belépés ettől függetlenül működik (AdminController).
 */
class AuthController
{
    private AuthService $authService;
    private ValidationService $validationService;
    private CompetitionService $competitionService;
    private RememberMeService $rememberMeService;
    private PasswordResetService $passwordResetService;

    /** A visszaállító token helye a sessionben (lásd showPasswordResetLink) */
    private const SESSION_RESET_TOKEN = 'password_reset_token';

    public function __construct()
    {
        $db = Database::getConnection();
        $mailConfig = require __DIR__ . '/../../config/mail.php';
        $emailService = new EmailService($mailConfig);

        $this->authService = new AuthService($db);
        $this->validationService = new ValidationService();
        $this->competitionService = new CompetitionService($db, $emailService);
        $this->rememberMeService = new RememberMeService($db);
        $this->passwordResetService = new PasswordResetService($db, $emailService);
    }

    // =====================================================================
    // Regisztráció
    // =====================================================================

    public function registerForm(): void
    {
        if (Session::isUser()) {
            redirect('/fiok');
        }

        $errors = [];
        $data = [];
        $this->renderAuth('register', 'Regisztráció - Okányi Biliárd Klub', $errors, $data);
    }

    public function register(): void
    {
        if (Session::isUser()) {
            redirect('/fiok');
        }

        $lastName = trim($_POST['last_name'] ?? '');
        $firstName = trim($_POST['first_name'] ?? '');

        $data = [
            // A két mezőt a szerver vonja össze, mindig magyar sorrendben
            // (családnév + utónév). Az űrlap a lastName/firstName kulcsokat
            // jeleníti meg újra hibánál, a 'name' csak a mentéshez kell.
            'lastName' => $lastName,
            'firstName' => $firstName,
            'name' => trim($lastName . ' ' . $firstName),
            'email' => trim($_POST['email'] ?? ''),
            'phone' => trim($_POST['phone'] ?? ''),
            'city' => trim($_POST['city'] ?? ''),
            'password' => $_POST['password'] ?? '',
            'passwordConfirm' => $_POST['password_confirm'] ?? '',
        ];

        $validator = $this->validationService->validateUserRegistration($data);

        if (!$validator->isValid()) {
            $this->renderAuth('register', 'Regisztráció - Okányi Biliárd Klub', $validator->getErrors(), $data);
            return;
        }

        try {
            $user = $this->authService->register(
                $data['name'],
                $data['email'],
                $data['phone'],
                $data['city'],
                $data['password']
            );
        } catch (AppException $e) {
            // Foglalt e-mail cím: a mező mellett jelezzük
            $errors = $e->getCode() === AppException::DUPLICATE_ENTRY
                ? ['email' => $e->getMessage()]
                : ['general' => 'A regisztráció nem sikerült. Kérjük, próbálja újra.'];

            $this->renderAuth('register', 'Regisztráció - Okányi Biliárd Klub', $errors, $data);
            return;
        } catch (\Throwable $e) {
            error_log('[AuthController] Regisztrációs hiba: ' . $e->getMessage());
            $this->renderAuth(
                'register',
                'Regisztráció - Okányi Biliárd Klub',
                ['general' => 'A regisztráció nem sikerült. Kérjük, próbálja újra.'],
                $data
            );
            return;
        }

        // Sikeres regisztráció után azonnali beléptetés
        Session::loginUser($user);
        Session::flash('success', 'Sikeres regisztráció. Üdvözlünk, ' . $user['name'] . '!');
        redirect($this->pullRedirectTarget());
    }

    // =====================================================================
    // Belépés
    // =====================================================================

    public function loginForm(): void
    {
        if (Session::isUser()) {
            redirect('/fiok');
        }

        // Honnan érkezett a felhasználó - belépés után ide térjen vissza
        if (!empty($_GET['tovabb'])) {
            $_SESSION['login_redirect'] = $this->sanitizeRedirect($_GET['tovabb']);
        }

        $errors = [];
        $data = [];
        $this->renderAuth('login', 'Belépés - Okányi Biliárd Klub', $errors, $data);
    }

    public function login(): void
    {
        if (Session::isUser()) {
            redirect('/fiok');
        }

        $data = [
            'email' => trim($_POST['email'] ?? ''),
            'password' => $_POST['password'] ?? '',
        ];

        $validator = $this->validationService->validateUserLogin($data);

        if (!$validator->isValid()) {
            $this->renderAuth('login', 'Belépés - Okányi Biliárd Klub', $validator->getErrors(), $data);
            return;
        }

        $user = $this->authService->attemptLogin($data['email'], $data['password']);

        if ($user === null) {
            // Nem árulja el, hogy az e-mail vagy a jelszó volt hibás
            $this->renderAuth(
                'login',
                'Belépés - Okányi Biliárd Klub',
                ['general' => 'Hibás e-mail cím vagy jelszó'],
                ['email' => $data['email']]
            );
            return;
        }

        Session::loginUser($user);

        // Belépési adatok megjegyzése, ha a látogató kérte. A tokent a
        // sütiben tároljuk, így a session lejárta után is visszaléptet.
        if (!empty($_POST['remember'])) {
            $this->rememberMeService->remember($user['id']);
        }

        Session::flash('success', 'Sikeres belépés. Üdv, ' . $user['name'] . '!');
        redirect($this->pullRedirectTarget());
    }

    public function logout(): void
    {
        // A megjegyzett belépés visszavonása ezen az eszközön: enélkül a
        // következő látogatáskor a süti azonnal újra beléptetne.
        $this->rememberMeService->forget();

        Session::logoutUser();
        Session::flash('success', 'Kiléptél a fiókodból.');
        redirect('/');
    }

    // =====================================================================
    // Elfelejtett jelszó
    // =====================================================================

    /**
     * Az e-mail cím bekérése, illetve küldés után a "nézd meg a postafiókod"
     * visszajelzés.
     *
     * Belépve is elérhető: a fiók oldalán a jelszócseréhez a jelenlegi
     * jelszó kell, és aki azt elfelejtette, innen kérhet újat.
     */
    public function forgotPasswordForm(): void
    {
        $sentTo = Session::getFlash('password_reset_sent');

        // A belépő oldalon beírt cím átjön, hogy ne kelljen újra begépelni
        $email = is_string($sentTo)
            ? $sentTo
            : mb_substr(trim((string) ($_GET['email'] ?? '')), 0, 255);

        if ($email === '' && Session::isUser()) {
            $email = Session::user()['email'];
        }

        $this->renderAuth('forgot-password', 'Elfelejtett jelszó - Okányi Biliárd Klub', [], [
            'email' => $email,
            'sent' => is_string($sentTo),
        ]);
    }

    /**
     * Visszaállító levél kérése.
     *
     * A válasz nem árulja el, hogy van-e fiók a címmel: létező és nem
     * létező címre ugyanaz a visszajelzés jelenik meg. Kivétel, ha a
     * levelező hibát ad - ezt el kell mondani, különben a tag hiába várna.
     */
    public function sendPasswordResetLink(): void
    {
        $data = ['email' => trim((string) ($_POST['email'] ?? ''))];

        $validator = $this->validationService->validatePasswordResetRequest($data);

        if (!$validator->isValid()) {
            $this->renderAuth('forgot-password', 'Elfelejtett jelszó - Okányi Biliárd Klub', $validator->getErrors(), $data);
            return;
        }

        try {
            $sent = $this->passwordResetService->requestReset($data['email']);
        } catch (\Throwable $e) {
            error_log('[AuthController] Jelszó-visszaállítás kérési hiba: ' . $e->getMessage());
            $sent = false;
        }

        if (!$sent) {
            $this->renderAuth('forgot-password', 'Elfelejtett jelszó - Okányi Biliárd Klub', [
                'general' => 'A levelet most nem sikerült elküldeni. Kérjük, próbáld újra néhány perc múlva,'
                    . ' vagy írj az info@okanyibiliard.hu címre.',
            ], $data);
            return;
        }

        // PRG: frissítéskor ne küldje újra az űrlapot
        Session::flash('password_reset_sent', $data['email']);
        redirect('/elfelejtett-jelszo');
    }

    /**
     * A levélben kapott hivatkozás megnyitása.
     *
     * A tokent a sessionbe tesszük, és token nélküli címre irányítunk. Így a
     * token nem marad a böngésző előzményeiben és a címsorban, és nem kerül
     * bele az oldal canonical és megosztási URL-jébe sem.
     *
     * A GET szándékosan nem használja fel a tokent: a levelezők
     * linkellenőrzői megnyitják a hivatkozást, mielőtt a tag rákattintana.
     */
    public function showPasswordResetLink(string $token): void
    {
        $_SESSION[self::SESSION_RESET_TOKEN] = mb_substr($token, 0, 128);
        redirect(PasswordResetService::RESET_PATH);
    }

    /**
     * Az új jelszó űrlapja, vagy a "lejárt hivatkozás" üzenet.
     */
    public function resetPasswordForm(): void
    {
        $user = $this->userForSessionToken();

        $this->renderAuth('reset-password', 'Új jelszó megadása - Okányi Biliárd Klub', [], ['user' => $user]);
    }

    /**
     * Az új jelszó mentése.
     *
     * Sikeres mentés után azonnal beléptetjük a tagot: a levél birtoklása
     * igazolta, hogy övé a fiók, és így nem kell még egyszer beírnia az
     * imént megadott jelszót. Minden más eszközön megszűnik a megjegyzett
     * belépés.
     */
    public function resetPassword(): void
    {
        $title = 'Új jelszó megadása - Okányi Biliárd Klub';
        $user = $this->userForSessionToken();

        if ($user === null) {
            $this->renderAuth('reset-password', $title, [], ['user' => null]);
            return;
        }

        $data = [
            'password' => $_POST['password'] ?? '',
            'passwordConfirm' => $_POST['password_confirm'] ?? '',
        ];

        $validator = $this->validationService->validatePasswordReset($data);

        if (!$validator->isValid()) {
            $this->renderAuth('reset-password', $title, $validator->getErrors(), ['user' => $user]);
            return;
        }

        try {
            $user = $this->passwordResetService->resetPassword(
                (string) $_SESSION[self::SESSION_RESET_TOKEN],
                $data['password']
            );
        } catch (AppException $e) {
            if ($e->getCode() === AppException::VALIDATION_ERROR) {
                $this->renderAuth('reset-password', $title, ['password' => $e->getMessage()], ['user' => $user]);
                return;
            }

            // A hivatkozás közben lejárt, vagy egy másik lapon már felhasználták
            unset($_SESSION[self::SESSION_RESET_TOKEN]);
            $this->renderAuth('reset-password', $title, [], ['user' => null]);
            return;
        } catch (\Throwable $e) {
            error_log('[AuthController] Jelszó-visszaállítási hiba: ' . $e->getMessage());
            $this->renderAuth('reset-password', $title, [
                'general' => 'Az új jelszó mentése nem sikerült. Kérjük, próbáld újra.',
            ], ['user' => $user]);
            return;
        }

        unset($_SESSION[self::SESSION_RESET_TOKEN]);

        // Ugyanaz, mint a saját jelszócserénél: ha azért kért új jelszót,
        // mert illetéktelen hozzáférést gyanít, a régi sütik ne léptessenek be
        $this->rememberMeService->forgetAllForUser($user['id']);

        // Új munkamenet-azonosító a jogosultság változásakor (session
        // fixation ellen)
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }

        Session::loginUser($user);
        Session::flash('success', 'Elmentettük az új jelszavadat, és be is léptettünk. A többi eszközödön az új jelszóval tudsz belépni.');
        redirect('/fiok');
    }

    /**
     * A sessionben tárolt visszaállító tokenhez tartozó fiók.
     *
     * Érvénytelen vagy lejárt tokennél a sessionből is eltávolítja, és null-t
     * ad vissza.
     */
    private function userForSessionToken(): ?array
    {
        $token = $_SESSION[self::SESSION_RESET_TOKEN] ?? null;

        if (!is_string($token) || $token === '') {
            return null;
        }

        $user = $this->passwordResetService->findUserByToken($token);

        if ($user === null) {
            unset($_SESSION[self::SESSION_RESET_TOKEN]);
        }

        return $user;
    }

    // =====================================================================
    // Fiók: saját nevezések
    // =====================================================================

    /**
     * A felhasználó által rögzített nevezések listája.
     */
    public function account(): void
    {
        $this->requireUser();

        $user = Session::user();
        $registrations = $this->competitionService->getRegistrationsByUser($user['id']);
        $passwordErrors = Session::getFlash('password_errors') ?: [];
        $deleteErrors = Session::getFlash('delete_errors') ?: [];

        $pageTitle = 'Fiókom - Okányi Biliárd Klub';

        ob_start();
        require __DIR__ . '/../Views/account/index.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }

    /**
     * Saját jelszó megváltoztatása.
     *
     * Erre a szervezői jelszó-visszaállítás után van a legnagyobb szükség: a
     * generált, véletlen jelszót a tag lecserélheti megjegyezhetőre. A
     * jelenlegi jelszót is kérjük, hogy egy eltulajdonított munkamenettel ne
     * lehessen kizárni a fiók tulajdonosát.
     */
    public function changePassword(): void
    {
        $this->requireUser();

        $userId = Session::userId();

        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $confirm = $_POST['new_password_confirm'] ?? '';

        $errors = [];

        if ($current === '') {
            $errors['currentPassword'] = 'Add meg a jelenlegi jelszavadat';
        }

        if (mb_strlen($new) < AuthService::MIN_PASSWORD_LENGTH) {
            $errors['newPassword'] = 'A jelszó legalább ' . AuthService::MIN_PASSWORD_LENGTH . ' karakter legyen';
        }

        if ($new !== $confirm) {
            $errors['newPasswordConfirm'] = 'A két jelszó nem egyezik';
        }

        if ($errors !== []) {
            Session::flash('password_errors', $errors);
            redirect('/fiok');
            return;
        }

        try {
            $this->authService->changeOwnPassword($userId, $current, $new);

            // A jelszóváltás minden MÁS eszközön kilépteti a felhasználót.
            // Ez itt szándékos: ha azért cserél jelszót, mert illetéktelen
            // hozzáférést gyanít, a régi süti ne léptessen be tovább.
            $this->rememberMeService->forgetAllForUser($userId);

            Session::flash('success', 'A jelszavad megváltozott. A többi eszközödön ki kell lépned és újra belépned.');
        } catch (AppException $e) {
            Session::flash('password_errors', ['currentPassword' => $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('[AuthController] Jelszóváltási hiba: ' . $e->getMessage());
            Session::flash('error', 'A jelszó módosítása nem sikerült. Kérjük, próbálja újra.');
        }

        redirect('/fiok');
    }

    /**
     * Saját fiók törlése.
     *
     * Visszafordíthatatlan, ezért a jelszó megadása kötelező - a nézetben
     * lévő megerősítő kérdés csak kényelmi réteg, az önmagában kijátszható.
     */
    public function deleteAccount(): void
    {
        $this->requireUser();

        $userId = Session::userId();
        $password = $_POST['password'] ?? '';

        if ($password === '') {
            Session::flash('delete_errors', ['password' => 'A fiók törléséhez add meg a jelszavadat']);
            redirect('/fiok');
            return;
        }

        try {
            $result = $this->authService->deleteOwnAccount($userId, $password);

            // A tokenek az idegen kulcs miatt amúgy is törlődnek, de a süti
            // a böngészőben marad: a forget() azt is eltakarítja, különben
            // minden kérésnél hiába próbálna visszaléptetni
            $this->rememberMeService->forget();
            $this->rememberMeService->forgetAllForUser($userId);

            // Csak a látogatói munkamenet szűnik meg. Ha ugyanebben a
            // böngészőben szervezői mód is aktív, az érintetlen marad - a
            // kettő szándékosan független.
            Session::logoutUser();

            $message = 'A fiókodat töröltük.';

            if ($result['withdrawn'] > 0) {
                $message .= ' A még nyitott versenyekre beadott nevezésed ('
                    . $result['withdrawn'] . ' db) visszavontuk.';
            }

            if ($result['anonymized'] > 0) {
                $message .= ' A lezárult versenyek névsorában a neved megmaradt,'
                    . ' az elérhetőségeidet eltávolítottuk.';
            }

            Session::flash('success', $message);
            redirect('/');
            return;
        } catch (AppException $e) {
            Session::flash('delete_errors', ['password' => $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('[AuthController] Fiók törlési hiba: ' . $e->getMessage());
            Session::flash('error', 'A fiók törlése nem sikerült. Kérjük, próbálja újra.');
        }

        redirect('/fiok');
    }

    /**
     * Saját nevezés visszavonása.
     */
    public function deleteRegistration(string $id): void
    {
        $this->requireUser();

        try {
            $this->competitionService->deleteOwnRegistration($id, Session::userId());
            Session::flash('success', 'A nevezést visszavontuk.');
        } catch (AppException $e) {
            Session::flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[AuthController] Nevezés törlési hiba: ' . $e->getMessage());
            Session::flash('error', 'A nevezés visszavonása nem sikerült. Kérjük, próbálja újra.');
        }

        redirect('/fiok');
    }

    // =====================================================================
    // Segédmetódusok
    // =====================================================================

    /**
     * Bejelentkezés megkövetelése; ha nincs, a belépő oldalra irányít,
     * megőrizve a szándékolt célt.
     */
    private function requireUser(): void
    {
        if (!Session::isUser()) {
            redirect('/belepes?tovabb=' . urlencode(currentUrl()));
        }
    }

    /**
     * A belépés után használandó cél kiolvasása és törlése a sessionből.
     */
    private function pullRedirectTarget(): string
    {
        $target = $_SESSION['login_redirect'] ?? '/fiok';
        unset($_SESSION['login_redirect']);

        return $target;
    }

    /**
     * Átirányítási cél szűrése: csak az oldalon belüli, egyszerű útvonalak
     * engedélyezettek, így nem lehet külső oldalra irányítani (open redirect).
     */
    private function sanitizeRedirect(string $target): string
    {
        if ($target === '' || !str_starts_with($target, '/') || str_starts_with($target, '//')) {
            return '/fiok';
        }

        return $target;
    }

    /**
     * Autentikációs nézet renderelése a fő layoutban.
     */
    private function renderAuth(string $view, string $pageTitle, array $errors, array $data): void
    {
        ob_start();
        require __DIR__ . '/../Views/auth/' . $view . '.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }
}
