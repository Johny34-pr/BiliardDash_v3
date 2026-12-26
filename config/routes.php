<?php

declare(strict_types=1);

/**
 * Útvonal definíciók
 * 
 * @var \App\Core\Router $router
 */

// === Keresőknek szóló végpontok ===
// Futásidőben állnak össze, hogy az új tartalom azonnal megjelenjen bennük.
// Szándékosan nem fizikai fájlok: a gyökér .htaccess a létező public/ fájlt
// előbb szolgálná ki, mint a front controllert.
$router->get('/sitemap.xml', 'SitemapController@index');
$router->get('/robots.txt', 'SitemapController@robots');

// === Publikus útvonalak ===

$router->get('/', 'HomeController@index');
// Hírarchívum: kereső, rendezés és lapozás query paraméterrel
// (?kereses=, ?rendezes=, ?oldal=). A főoldalon csak a legfrissebbek állnak.
$router->get('/hirek', 'NewsController@index');
$router->get('/hirek/{id}', 'NewsController@show');
$router->get('/galeria', 'GalleryController@index');
// Az "archiv" a paraméteres minta ELŐTT szerepel, hogy ne album
// azonosítóként értelmeződjön
$router->get('/galeria/archiv', 'GalleryController@archive');
$router->get('/galeria/{albumId}', 'GalleryController@show');
$router->get('/nevezes', 'CompetitionController@index');

// === Versenyeink ===
//
// A közelgő és a lezárult versenyek külön oldalon. A konkrét útvonalak a
// paraméteres minta ELŐTT szerepelnek, hogy a "kozelgo" és a "korabbi" szó
// ne versenyazonosítóként értelmeződjön.
$router->get('/versenyeink', 'CompetitionController@upcoming');
$router->get('/versenyeink/kozelgo', 'CompetitionController@upcoming');
$router->get('/versenyeink/korabbi', 'CompetitionController@past');
$router->get('/versenyeink/{versenyId}/jegyzokonyv', 'CompetitionController@protocol');

// === Közvetítések ===
//
// Az élő adás és a korábbi közvetítések EGY oldalon, kereséssel: ami most
// fut, az a lista élén áll, a többi a visszatekintés. A keresőszó és a
// lapszám query paraméter (?kereses=, ?oldal=), amit a router nem is lát,
// ezért nincs hozzájuk külön útvonal.
//
// Nem kapcsolható modul: közvetítés nélkül a menüpont magától nem jelenik
// meg, az útvonal viszont él, hogy egy mentett hivatkozás ne adjon 404-et.
$router->get('/kozvetitesek', 'BroadcastController@index');

// Tartalmi oldalak. A Rólunk, az Emlékoldal, a Csapataink és az adatkezelési tájékoztató
// szövege a szervezői felületen szerkeszthető; a Társhonlapok statikus.
$router->get('/rolunk', 'PageController@about');
$router->get('/emlekoldal', 'PageController@memorial');
$router->get('/tarshonlapok', 'PageController@partners');
$router->get('/csapataink', 'PageController@teams');
$router->get('/adatkezeles', 'PageController@privacy');
// A nevezői lista belépés nélkül is elérhető (csak nevek, elérhetőségek nélkül).
// Az export ugyanezt az adatkört adja CSV-ben, ezért szintén nyilvános.
$router->get('/nevezes/{versenyId}/nevezok/export', 'CompetitionController@exportRegistrants');
$router->get('/nevezes/{versenyId}/nevezok', 'CompetitionController@registrants');
$router->get('/nevezes/{versenyId}', 'CompetitionController@showForm');
$router->post('/nevezes/{versenyId}', 'CompetitionController@submitRegistration');

// === Ranglista (kapcsolható modul) ===
//
// A szezon pontversenye. Kikapcsolt állapotban az útvonalai nincsenek is
// regisztrálva, ezért a router 404-et ad rájuk - ugyanaz a minta, mint a
// fórumnál.
if (rankingEnabled()) {
    $router->get('/ranglista', 'RankingController@index');
    // Az "archiv" a paraméteres minta ELŐTT szerepel, hogy ne szezon
    // azonosítóként értelmeződjön
    $router->get('/ranglista/archiv', 'RankingController@archive');
    $router->get('/ranglista/{seasonId}', 'RankingController@show');
}

// === Támogatók (kapcsolható modul) ===
if (supportersEnabled()) {
    $router->get('/tamogatok', 'SupporterController@index');
}

// === Fórum (kommentelés vendégként és belépve) ===
//
// A fórum kapcsolható modul, és alapértelmezetten inaktív. Kikapcsolt
// állapotban az útvonalai nincsenek is regisztrálva, ezért a router 404-et
// ad rájuk. Ez erősebb védelem, mint egy nézetbeli elrejtés: a mentett
// hivatkozáson keresztül sem érhető el a tartalom.
if (forumEnabled()) {
    $router->get('/forum', 'ForumController@index');
    // A konkrét útvonalak a paraméteres minta előtt szerepelnek, hogy a
    // "/forum/uj" ne a topik azonosítójaként értelmeződjön.
    $router->get('/forum/uj', 'ForumController@createForm');
    $router->post('/forum/uj', 'ForumController@store');
    $router->post('/forum/hozzaszolas/{id}/ertekeles', 'ForumController@vote');
    $router->get('/forum/{id}', 'ForumController@show');
    $router->post('/forum/{id}/hozzaszolas', 'ForumController@storeComment');
}

// === Felhasználói fiókok (publikus, az admin belépéstől független) ===

$router->get('/regisztracio', 'AuthController@registerForm');
$router->post('/regisztracio', 'AuthController@register');
$router->get('/belepes', 'AuthController@loginForm');
$router->post('/belepes', 'AuthController@login');
$router->get('/kilepes', 'AuthController@logout');

// Elfelejtett jelszó: a tag e-mailben kap egy egyszer használható, 60 percig
// érvényes hivatkozást. A tokenes cím a tokent a sessionbe teszi, és a token
// nélküli /jelszo-visszaallitas oldalra irányít, ahol az új jelszó megadható.
$router->get('/elfelejtett-jelszo', 'AuthController@forgotPasswordForm');
$router->post('/elfelejtett-jelszo', 'AuthController@sendPasswordResetLink');
$router->get('/jelszo-visszaallitas', 'AuthController@resetPasswordForm');
$router->post('/jelszo-visszaallitas', 'AuthController@resetPassword');
$router->get('/jelszo-visszaallitas/{token}', 'AuthController@showPasswordResetLink');

// Fiók - saját nevezések és jelszó kezelése
$router->get('/fiok', 'AuthController@account');
$router->post('/fiok/nevezes/{id}/visszavonas', 'AuthController@deleteRegistration');
// Saját jelszó megváltoztatása: a szervezői visszaállítás után a tag
// lecserélheti a generált jelszót megjegyezhetőre
$router->post('/fiok/jelszo', 'AuthController@changePassword');
// Saját fiók törlése. A jelszó megadása kötelező, és visszafordíthatatlan.
$router->post('/fiok/torles', 'AuthController@deleteAccount');

// === Admin útvonalak (session-alapú autentikáció szükséges) ===

$router->get('/admin', 'AdminController@dashboard');
$router->get('/admin/login', 'AdminController@loginForm');
$router->post('/admin/login', 'AdminController@login');
$router->get('/admin/logout', 'AdminController@logout');

// Admin - Hírkezelés
$router->get('/admin/hirek', 'AdminController@newsList');
$router->get('/admin/hirek/uj', 'AdminController@newsCreate');
$router->post('/admin/hirek/uj', 'AdminController@newsStore');
$router->get('/admin/hirek/{id}/szerkeszt', 'AdminController@newsEdit');
$router->post('/admin/hirek/{id}/szerkeszt', 'AdminController@newsUpdate');
$router->post('/admin/hirek/{id}/torol', 'AdminController@newsDelete');

// Admin - Galéria kezelés
// A "kep/..." útvonal a paraméteres minták előtt szerepel, hogy a "kep"
// szó ne album azonosítóként értelmeződjön.
$router->get('/admin/galeria', 'AdminController@albumList');
$router->post('/admin/galeria/uj', 'AdminController@albumStore');
$router->post('/admin/galeria/kep/{id}/torol', 'AdminController@imageDelete');
// Egy helyezés műveletei az azonosítója alapján, album nélkül
$router->post('/admin/galeria/helyezett/{id}/szerkeszt', 'AdminController@placementUpdate');
$router->post('/admin/galeria/helyezett/{id}/torol', 'AdminController@placementDelete');
$router->get('/admin/galeria/{id}/feltolt', 'AdminController@imageUploadForm');
$router->post('/admin/galeria/{id}/feltolt', 'AdminController@imageUpload');
$router->get('/admin/galeria/{id}/helyezettek', 'AdminController@placementList');
$router->post('/admin/galeria/{id}/helyezettek', 'AdminController@placementStore');
$router->post('/admin/galeria/{id}/boritokep', 'AdminController@albumSetCover');
$router->post('/admin/galeria/{id}/archivalas', 'AdminController@albumToggleArchived');
$router->post('/admin/galeria/{id}/szerkeszt', 'AdminController@albumUpdate');
$router->post('/admin/galeria/{id}/torol', 'AdminController@albumDelete');

// Admin - Versenykezelés
$router->get('/admin/versenyek', 'AdminController@competitionList');
$router->get('/admin/versenyek/uj', 'AdminController@competitionCreate');
$router->post('/admin/versenyek/uj', 'AdminController@competitionStore');
$router->get('/admin/versenyek/{id}/szerkeszt', 'AdminController@competitionEdit');
$router->post('/admin/versenyek/{id}/szerkeszt', 'AdminController@competitionUpdate');
$router->post('/admin/versenyek/{id}/torol', 'AdminController@competitionDelete');
// Körlevél a tagoknak: versenykiírás vagy a nevezés megnyílása
$router->post('/admin/versenyek/{id}/ertesites', 'AdminController@competitionNotify');
$router->get('/admin/versenyek/{id}/nevezesek', 'AdminController@registrationList');
$router->post('/admin/versenyek/{id}/nevezesek', 'AdminController@registrationStore');
$router->get('/admin/versenyek/{id}/export', 'AdminController@exportCsv');
// Jegyzőkönyv feltöltése és törlése. A "torol" a paraméteres minta után
// jön, ezért külön, hosszabb útvonalon szerepel.
$router->post('/admin/versenyek/{id}/jegyzokonyv', 'AdminController@protocolUpload');
$router->post('/admin/versenyek/{id}/jegyzokonyv/torol', 'AdminController@protocolDelete');
// Egy konkrét nevezés törlése szervezői jogkörben
$router->post('/admin/versenyek/nevezes/{id}/torol', 'AdminController@registrationDelete');
$router->post('/admin/versenyek/nevezes/{id}/felhasznalo', 'AdminController@registrationReassign');

// Admin - Közvetítések
// Lista, felvitel és szerkesztés egy oldalon, a szezonokhoz hasonlóan: a
// közvetítés néhány mezőből áll, és a műveletei egy kattintásosak.
// Az "uj" a paraméteres minták ELŐTT szerepel, hogy ne közvetítés
// azonosítóként értelmeződjön.
$router->get('/admin/kozvetitesek', 'AdminController@broadcastList');
$router->post('/admin/kozvetitesek/uj', 'AdminController@broadcastStore');
$router->post('/admin/kozvetitesek/{id}/szerkeszt', 'AdminController@broadcastUpdate');
// Az élő jelzés külön művelet: egy kattintással kapcsolható, anélkül hogy a
// szerkesztő űrlapot be kellene küldeni
$router->post('/admin/kozvetitesek/{id}/elo', 'AdminController@broadcastToggleLive');
$router->post('/admin/kozvetitesek/{id}/torol', 'AdminController@broadcastDelete');

// Admin - Szerkesztő végpontjai (JSON, a TinyMCE hívja)
$router->post('/admin/media/kep', 'AdminMediaController@uploadImage');
$router->post('/admin/media/dokumentum', 'AdminMediaController@uploadDocument');
$router->get('/admin/media/lista', 'AdminMediaController@library');
$router->get('/admin/media/hivatkozasok', 'AdminMediaController@linkList');

// Admin - Regisztrált felhasználók
// Nincs létrehozás: fiókot a látogató hoz létre a nyilvános regisztráción.
$router->get('/admin/felhasznalok', 'AdminController@userList');
$router->get('/admin/felhasznalok/{id}/szerkeszt', 'AdminController@userEdit');
$router->post('/admin/felhasznalok/{id}/szerkeszt', 'AdminController@userUpdate');
// Jelszó visszaállítása: a rendszer új jelszót generál, a szervező adja át
$router->post('/admin/felhasznalok/{id}/jelszo', 'AdminController@userResetPassword');
$router->post('/admin/felhasznalok/{id}/torol', 'AdminController@userDelete');

// Admin - Tartalmi oldalak (Rólunk, Emlékoldal, Adatkezelési tájékoztató)
// Nincs létrehozás és törlés: az oldalak fix útvonalon élnek, csak a
// tartalmuk szerkeszthető.
$router->get('/admin/oldalak', 'AdminController@pageList');
$router->get('/admin/oldalak/{id}/szerkeszt', 'AdminController@pageEdit');
$router->post('/admin/oldalak/{id}/szerkeszt', 'AdminController@pageUpdate');

// Admin - Oldalbeállítások (a kapcsolható modulok itt állíthatók)
$router->get('/admin/beallitasok', 'AdminController@settings');
$router->post('/admin/beallitasok', 'AdminController@settingsUpdate');

// Admin - Szezonok. A szezon két helyen rendez: a galéria archívumában és a
// ranglistán, ezért a kezelése önálló felület.
$router->get('/admin/szezonok', 'AdminController@seasonList');
$router->post('/admin/szezonok/uj', 'AdminController@seasonStore');
$router->post('/admin/szezonok/{id}/szerkeszt', 'AdminController@seasonUpdate');
$router->post('/admin/szezonok/{id}/aktualis', 'AdminController@seasonMakeCurrent');
$router->post('/admin/szezonok/{id}/archivalas', 'AdminController@seasonToggleArchived');
$router->post('/admin/szezonok/{id}/torol', 'AdminController@seasonDelete');

// Admin - Ranglista pontszámok
// A "pont/..." útvonalak a paraméteres verseny-minta ELŐTT szerepelnek, hogy
// a "pont" szó ne versenyazonosítóként értelmeződjön.
if (rankingEnabled()) {
    $router->get('/admin/ranglista', 'AdminController@rankingList');
    $router->post('/admin/ranglista/pont/{id}/szerkeszt', 'AdminController@rankingEntryUpdate');
    $router->post('/admin/ranglista/pont/{id}/torol', 'AdminController@rankingEntryDelete');
    $router->get('/admin/ranglista/{competitionId}', 'AdminController@rankingEdit');
    $router->post('/admin/ranglista/{competitionId}', 'AdminController@rankingEntryStore');
    $router->post('/admin/ranglista/{competitionId}/atvetel', 'AdminController@rankingImport');
}

// Admin - Fórum moderálás
// Csak akkor elérhető, ha a fórum modul aktív: kikapcsolt fórumnál nincs
// mit moderálni, a beállítások oldalon viszont bármikor visszakapcsolható.
if (forumEnabled()) {
    // A konkrét útvonalak a paraméteres minták előtt szerepelnek.
    $router->get('/admin/forum', 'AdminController@topicList');
    $router->get('/admin/forum/hozzaszolasok', 'AdminController@commentList');
    $router->post('/admin/forum/hozzaszolas/{id}/elrejt', 'AdminController@commentToggleHidden');
    $router->post('/admin/forum/hozzaszolas/{id}/torol', 'AdminController@commentDelete');
    $router->post('/admin/forum/{id}/elrejt', 'AdminController@topicToggleHidden');
    $router->post('/admin/forum/{id}/lezar', 'AdminController@topicToggleLocked');
    $router->post('/admin/forum/{id}/torol', 'AdminController@topicDelete');
}

// Admin - Támogatók (kapcsolható modul)
if (supportersEnabled()) {
    $router->get('/admin/tamogatok', 'AdminController@supporterList');
    $router->post('/admin/tamogatok/uj', 'AdminController@supporterStore');
    $router->post('/admin/tamogatok/{id}/szerkeszt', 'AdminController@supporterUpdate');
    $router->post('/admin/tamogatok/{id}/torol', 'AdminController@supporterDelete');
}
