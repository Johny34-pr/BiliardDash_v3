# Bugfix: versenyértesítők küldése a háttérben

## Introduction

A versenyekhez kapcsolódó körlevelek (új versenykiírás, nevezés megnyílása) jelenleg a szervezői kérés futása alatt, címzettenként egymás után mennek ki. Három helyről indulnak: az új verseny mentésekor bejelölt „értesítés” opcióval, a versenylista kézi „értesítés kiküldése” gombjával, és a vezérlőpult (áttekintő oldal) betöltésekor az esedékes nevezésindítási értesítéseknél.

A szervező által tapasztalt hiba: küldés közben a vezérlőpult oldala végig tölt, a kiszolgáló a többi kérésre sem válaszol (lehal), a küldés végén pedig az oldal HTTP 500-as hibával tér vissza a visszajelzés helyett. A cél, hogy a levelek a háttérben, a webkéréstől függetlenül menjenek ki, a szervező pedig azonnal visszajelzést kapjon.

A nevezési visszaigazoló levél hívása ki van kapcsolva a kódban, mert kérésen belül futna. A javítás ezt is visszakapcsolja, háttérküldéssel.

Az éles környezet osztott tárhely, ahol cron (időzített feladat) beállítható.

## Bug Analysis

### Current Behavior (Defect)

1.1 WHEN a szervező új versenyt ment bejelölt értesítéssel THEN the system a mentési kérésen belül, címzettenként sorban elküldi az összes levelet, és a válasz (átirányítás) csak az utolsó levél után érkezik meg

1.2 WHEN a szervező a versenylistán kézzel elindítja a versenykiírási vagy nevezésindítási értesítést THEN the system a kérésen belül küldi ki az összes levelet, és addig az oldal töltést jelez

1.3 WHEN a szervező megnyitja a vezérlőpultot, és van esedékes nevezésindítási értesítés THEN the system az oldal megjelenítése előtt, a kérésen belül küldi ki az összes levelet

1.4 WHEN a kiküldés ideje meghaladja a PHP futási időkorlátját THEN the system a kérést HTTP 500-as hibával szakítja meg, a szervező nem kap visszajelzést, és a kiküldés eredménye nem kerül rögzítésre

1.5 WHEN a kiküldés a kérésen belül fut THEN the system a kérés teljes idejére lefoglalja a szervező munkamenetét és egy kiszolgálói folyamatot, ezért a szervező más oldalai és a kiszolgáló többi kérése is várakozik vagy elakad

1.6 WHEN egy kérésen belüli kiküldés megszakad (időkorlát, hiba vagy a böngésző bezárása) THEN the system a már lefoglalt értesítést félbehagyja: a még nem értesített tagok nem kapják meg a levelet, és a kiküldés nem folytatható

1.7 WHEN egy nevezés rögzítésre kerül (saját nevezés vagy szervező által felvitt nevezés) THEN the system nem küld visszaigazoló levelet, mert a kérésen belüli küldés hívása ki van kapcsolva

### Expected Behavior (Correct)

2.1 WHEN a szervező új versenyt ment bejelölt értesítéssel THEN the system SHALL a leveleket kiküldésre előjegyezni, és levélküldés nélkül, azonnal visszairányítani a versenylistára

2.2 WHEN a szervező a versenylistán kézzel elindítja a versenykiírási vagy nevezésindítási értesítést THEN the system SHALL a leveleket kiküldésre előjegyezni, és levélküldés nélkül, azonnal visszairányítani a versenylistára

2.3 WHEN a szervező megnyitja a vezérlőpultot, és van esedékes nevezésindítási értesítés THEN the system SHALL legfeljebb előjegyezni az értesítést, és az oldalt levélküldés nélkül megjeleníteni

2.4 WHEN egy értesítés kiküldésre elő lett jegyezve THEN the system SHALL a leveleket egy webkéréstől független háttérfeldolgozóval (időzített feladattal) küldeni ki, olyan adagokban, amelyek egyenként a futási időkorláton belül végeznek

2.5 WHEN egy értesítés kiküldésre elő lett jegyezve THEN the system SHALL a szervezőnek azonnal jelezni, hogy hány tagnak lett előjegyezve a levél, és hogy a küldés a háttérben folyik

2.6 WHEN a háttérfeldolgozó egy futása megszakad THEN the system SHALL a következő futáskor a még el nem küldött levelekkel folytatni, a már elküldötteket újraküldés nélkül

2.7 WHEN a szervező megnyitja a versenylistát THEN the system SHALL versenyenként megmutatni az értesítések állapotát: előjegyezve / folyamatban, kiküldve (elküldött és sikertelen levelek száma), vagy sikertelen

2.8 WHEN egy értesítés minden levele végleg sikertelen THEN the system SHALL az értesítést újra kiküldhetővé tenni, és a hiba okát a szervezői felületen megjeleníteni

2.9 WHEN egy nevezés rögzítésre kerül (saját nevezés vagy szervező által felvitt nevezés) THEN the system SHALL a nevező címére egy visszaigazoló levelet előjegyezni, levélküldés nélkül, és a háttérfeldolgozóval kiküldeni

2.10 WHEN ugyanarra a nevezésre a visszaigazolás előjegyzése többször fut le THEN the system SHALL nevezésenként legfeljebb egy visszaigazoló levelet küldeni

### Unchanged Behavior (Regression Prevention)

3.1 WHEN ugyanarról a versenyről ugyanazt az értesítést többször indítják el (gomb, vezérlőpult, időzített futás, párhuzamos kérések) THEN the system SHALL CONTINUE TO legfeljebb egyszer kiküldeni minden tagnak

3.2 WHEN egy értesítés legalább egy tagnak kiment THEN the system SHALL CONTINUE TO kiküldöttnek tekinteni, és nem engedni a teljes újraküldést

3.3 WHEN nincs regisztrált tag THEN the system SHALL CONTINUE TO kihagyni az értesítést, és erről a szervezőnek visszajelzést adni

3.4 WHEN egy cím kézbesítése sikertelen THEN the system SHALL CONTINUE TO a többi címzettnek kiküldeni a levelet, és a sikertelen címeket naplózni

3.5 WHEN a levelek kimennek THEN the system SHALL CONTINUE TO minden tagnak külön levelet küldeni, hogy egyik tag se lássa a többiek címét, változatlan tárggyal, tartalommal és burkolattal

3.6 WHEN egy verseny nevezése megnyílik, és az értesítés még nincs előjegyezve vagy kiküldve THEN the system SHALL CONTINUE TO azt esedékesnek tekinteni, és lejárt nevezési határidejű versenyről nem értesíteni

3.7 WHEN a `tools/send-notifications.php --check` fut THEN the system SHALL CONTINUE TO csak jelentést adni, levelet nem küldeni

3.8 WHEN a szervező jelszót állít be egy tagnak THEN the system SHALL CONTINUE TO az egyedi értesítő levelet a jelenlegi módon elküldeni

3.9 WHEN a levélküldés átvitele `smtp`, `mail` vagy `log` THEN the system SHALL CONTINUE TO a beállított átvitellel, a meglévő hibakezeléssel és hibaüzenetekkel küldeni

3.10 WHEN a visszaigazoló levél nem küldhető ki THEN the system SHALL CONTINUE TO a nevezést érvényesnek tekinteni, és a nevezés rögzítését nem visszavonni

3.11 WHEN egy nevezés a szabályok miatt elutasításra kerül (még nem nyílt meg, lejárt határidő, ismétlődő nevezés) THEN the system SHALL CONTINUE TO a jelenlegi hibaüzenettel elutasítani, és visszaigazoló levelet nem előjegyezni
