# `Race` — API endpoint pre preteky

Súbor: `endpoints/race.php`

Trieda definuje REST endpointy pre preteky — zoznam, detail, prihlasovanie/odhlasovanie účastníkov, notifikácie a platby súvisiace s pretekmi.

---

## Registrácia routes (`init()`)

| Metóda | Cesta                               | Handler              | Auth |
| ------ | ----------------------------------- | -------------------- | ---- |
| GET    | `/races`                            | `races`              | nie  |
| ANY    | `/race/`                            | `warn_race_required` | nie  |
| GET    | `/race/{race_id}`                   | `detail`             | nie  |
| GET    | `/race/{race_id}/redirect`          | `redirect`           | nie  |
| GET    | `/race/{race_id}/relations`         | `relations`          | áno  |
| POST   | `/race/{race_id}/signin/{user_id}`  | `signin`             | áno  |
| POST   | `/race/{race_id}/signout/{user_id}` | `signout`            | áno  |
| POST   | `/race/{race_id}/notify`            | `notify`             | áno  |
| GET    | `/race/{race_id}/payments`          | `payments`           | áno  |

`{race_id}` a `{user_id}` sú obmedzené na číselné hodnoty (`[0-9]+`).

---

## Metódy

### `warn_race_required()`

Zachytáva požiadavky na `/race/` bez `race_id`. Vždy vyhodí `ApiException` (404) s hláškou, že `race_id` je povinné.

### `redirect($race_id)`

Presmeruje (HTTP 302) na stránku: `Config::$g_baseadr . "race_info_show.php?id_zav=" . $race_id`.

### `races()`

Vráti zoznam pretekov od zadaného dátumu.

- **Input:** `from_date` (voliteľný, ISO dátum). Ak chýba, použije sa aktuálny dátum (`Utils::getCurrentDate()`).
- **Logika:** vyberie `id` pretekov, kde `datum >= from_date` **alebo** `datum2 >= from_date` (t.j. preteky, ktoré ešte prebiehajú alebo len začnú), zoradené podľa `datum`.
- Pre každé preteky sa detail dotiahne cez `RaceUtils::get_race_info($id)`.

### `detail($race_id)`

Vráti detail pretekov + zoznam prihlásených účastníkov.

- Základ: `RaceUtils::get_race_info($race_id)`.
- Rozšírené o kľúč `everyone` — pole všetkých prihlásených na dané preteky (tabuľka `TBL_ZAVXUS`), s kategóriou, dopravou, ubytovaním a SI-čipom (buď vlastný čip účastníka, alebo prepísaný pre konkrétne preteky).

### `relations($race_id)`

Vráti vzťah prihláseného používateľa (a jeho "oveciek", pozri `chief_pay`) k daným pretekom — teda kto z jeho skupiny je/nie je na preteky prihlásený.

- **Logika:** `LEFT JOIN` medzi všetkými relevantnými používateľmi (`user.id = Session::$user_id OR user.chief_pay = Session::$user_id`) a ich prípadným záznamom v `TBL_ZAVXUS` pre dané preteky. Príznak `is_signed_in` hovorí, či záznam existuje.

### `signin($race_id, $user_id)`

Prihlási (alebo aktualizuje existujúcu prihlášku) používateľa na preteky.

- **Input:** `category` (povinné, neprázdne), `note`, `note_internal`, `transport` (bool), `accommodation` (bool), a `transport_shared` (int) — ale iba ak majú preteky nastavenú "zdieľanú dopravu" (`transport == 3` v `TBL_RACE`).
- **Kontroly (v poradí):**
  1. `SessionUtils::require_managing_this_user($user_id)` — prihlásený musí mať právo spravovať cieľového `$user_id` (seba alebo svoju "ovečku").
  2. `SessionUtils::require_entry_is_not_locked($user_id)` — prihláška používateľa nesmie byť uzamknutá.
  3. `RaceUtils::require_race_is_not_cancelled($race_id)` — preteky nesmú byť zrušené.
  4. `RaceDeadlines::registration_term($race)` musí byť rôzne od `0`, inak `404` (uzávierka prihlášok vypršala) — pri presných termínoch pozri nižšie.
- **Termíny** (`boilerplate/race_deadlines.php`, rovnako ako members web):
  - *Presné* (kluby s members >= 3.5.2.678, rozpoznané podľa stĺpca `transport_do`): termín je otvorený, kým `now < prihlaskyN`; termín môže byť aj v deň pretekov, deň pretekov uzatvára prihlášky len ak preteky nemajú termín. Doprava a ubytovanie majú vlastné termíny `transport_do` / `ubytovani_do` (prázdne = `prihlasky1`). Po uzávierke prihlášok sa pri existujúcej prihláške dajú meniť už len otvorené služby; zmena uzavretej služby vráti `409`. Člen upravuje vlastnú prihlášku len v termíne, v ktorom ju podal; úprava inej prihlášky (správca) ju presunie do aktuálneho termínu. Po uzávierke sa kategória a poznámky ignorujú (ako na webe). Registrátor a admin môžu meniť služby aj po termíne.
  - *Pôvodné* (staršie members): termín je polnoc posledného dňa, otvorený do +25 h; v deň pretekov a neskôr sa prihlásiť nedá.
- **Logika dopravy:** ak sú preteky so zdieľanou dopravou a používateľ ju nechce (`transport_shared` je prázdne/0), transport sa vynuluje (`transport = 0`).
- **Upsert:** ak už existuje záznam v `TBL_ZAVXUS` pre daného používateľa a preteky, urobí sa `UPDATE`, inak `INSERT`.

### `signout($race_id, $user_id)`

Odhlási používateľa z pretekov (zmaže záznam z `TBL_ZAVXUS`).

- Rovnaké kontroly ako pri `signin`: `require_managing_this_user`, `require_entry_is_not_locked`, `require_race_is_not_cancelled`.
- Okrem registrátora a admina: prihlášky musia byť otvorené, člen sa odhlasuje len v termíne svojej prihlášky a (presné termíny) nesmie mať rezervovanú službu po jej termíne — inak `409`.
- Ak používateľ nie je prihlásený, nič sa nestane.

### `notify($race_id)`

Odošle push notifikáciu súvisiacu s pretekmi.

- **Prístup:** vyžaduje `Session::$policy_mng_big` (veľký tréner).
- **Input:** `title`, `body`, `image` (voliteľná URL adresa).
- Zostaví `NotifyContent`, priradí `topic` = `Session::$clubname`, event typu `EVENT_RACE` s `$race_id`, a odošle cez `Notifications::send()`.

### `payments($race_id)`

Vráti zoznam platieb súvisiacich s danými pretekmi.

- **Prístup:** vyžaduje `MASK_MNG_BIG` **aj** `MASK_FIN` (rovnako ako `Finances::payment_delete`/`payments_import`).
- Vracia rovnaké stĺpce ako `Finances::detail`, okrem info o pretekoch (keďže `race_id` je už zadané), filtrované podľa `fin.id_zavod = $race_id`.

---

## Formát requestov a odpovedí (JSON)

### Poznámka k niektorým kľúčom

Nikto už netuší, čo znamenajú nasledovné kľúče. Ich prítomnosť je tu čisto z historických dôvodov.

| Kľúč     | Hodnota v 99% |
| -------- | ------------- |
| `rank21` | `"0"`         |
| `sport`  | `null`        |

### `GET /races`

**Input (query):**

| Kľúč        | Povinný | Poznámka                          |
| ----------- | ------- | --------------------------------- |
| `from_date` | nie     | ISO dátum, default = dnešný dátum |

**Output:** pole objektov

```json
[
  {
    "race_id": 7,
    "dates": ["2026-04-12"],
    "entries": ["2026-03-01", "2026-03-20"],
    "name": "Jarný beh 2026",
    "cancelled": false,
    "club": "TJ Sokol",
    "link": "http://example.com/preteky",
    "place": "Bratislava",
    "type": "Bežecký pretek",
    "sport": null,
    "rankings": ["Slovenský pohár"],
    "rank21": "0",
    "note": "Prezentácia od 8:00",
    "transport": 3,
    "accommodation": 1,
    "entry_term": 1,
    "entry_deadlines": ["2026-03-01T23:59:59+01:00", "2026-03-20T23:59:59+01:00"],
    "transport_open": true,
    "transport_deadline": "2026-03-01T23:59:59+01:00",
    "accommodation_open": true,
    "accommodation_deadline": "2026-02-25T20:00:00+01:00",
    "categories": ["M21", "W21"]
  },
  {
    "race_id": 9,
    "dates": ["2026-05-03", "2026-05-04"],
    "entries": ["2026-04-01"],
    "name": "Letný maratón",
    "cancelled": false,
    "club": "AK Rýchlik",
    "link": null,
    "place": "Košice",
    "type": "Cestný beh",
    "sport": null,
    "rankings": [],
    "rank21": "0",
    "note": null,
    "transport": 0,
    "accommodation": 0,
    "categories": []
  }
]
```

---

### `GET /race/{race_id}`

**Output:**

```json
{
  "race_id": 7,
  "dates": ["2026-04-12"],
  "entries": ["2026-03-01"],
  "name": "Jarný beh 2026",
  "cancelled": false,
  "club": "TJ Sokol",
  "link": "http://example.com/preteky",
  "place": "Bratislava",
  "type": "Bežecký pretek",
  "sport": null,
  "rankings": ["Slovenský pohár"],
  "rank21": "0",
  "note": "Prezentácia od 8:00",
  "transport": 3,
  "accommodation": 1,
  "categories": ["M21", "W21"],
  "everyone": [
    {
      "user_id": 12,
      "name": "Ján",
      "surname": "Novák",
      "reg": "SVK12345",
      "category": "M21",
      "note": "Alergia na orechy",
      "note_internal": "VIP",
      "transport": 1,
      "transport_shared": null,
      "accommodation": 2,
      "si_chip": 123456
    }
  ]
}
```

---

### `GET /race/{race_id}/redirect`

Bez JSON tela — HTTP `302` presmerovanie.

---

### `GET /race/{race_id}/relations`

**Output:**

```json
[
  {
    "user_id": 12,
    "name": "Ján",
    "surname": "Novák",
    "sort_name": "Novák Ján",
    "reg": "SVK12345",
    "race_id": 7,
    "category": "M21",
    "note": "Alergia na orechy",
    "note_internal": "VIP",
    "transport": 1,
    "transport_shared": null,
    "accommodation": 2,
    "is_signed_in": true,
    "si_chip": 123456
  }
]
```

---

### `POST /race/{race_id}/signin/{user_id}`

**Input:**

```json
{
  "category": "M21",
  "note": "Alergia na orechy",
  "note_internal": "",
  "transport": true,
  "accommodation": false,
  "transport_shared": 2
}
```

| Kľúč               | Povinný        | Poznámka                                                         |
| ------------------ | -------------- | ---------------------------------------------------------------- |
| `category`         | áno, neprázdne | kategória                                                        |
| `note`             | áno\*          | verejná poznámka                                                 |
| `note_internal`    | áno\*          | interná poznámka                                                 |
| `transport`        | áno\*          | bool                                                             |
| `accommodation`    | áno\*          | bool                                                             |
| `transport_shared` | podmienene     | len ak majú preteky `transport == 3`; inak sa neposiela/ignoruje |

\* `Input` je vytvorený s `required: true`, takže tieto kľúče sa očakávajú vždy (aj keď prázdne/`null`, podľa filtra).

**Output:** bez tela.

---

### `POST /race/{race_id}/signout/{user_id}`

**Input:** bez tela.
**Output:** bez tela.

---

### `POST /race/{race_id}/notify`

**Input:**

```json
{
  "title": "Zmena štartu",
  "body": "Štart pretekov sa posúva o 30 minút.",
  "image": "https://example.com/banner.jpg"
}
```

| Kľúč    | Povinný | Poznámka           |
| ------- | ------- | ------------------ |
| `title` | áno     | nadpis notifikácie |
| `body`  | áno     | text notifikácie   |
| `image` | nie     | URL adresa obrázka |

**Output:** výsledok `Notifications::send()` — vráti informácie z Google.

---

### `GET /race/{race_id}/payments`

**Output:**

```json
[
  {
    "fin_id": 101,
    "editor_user_id": 5,
    "editor_sort_name": "Kováč Peter",
    "user_id": 12,
    "user_sort_name": "Novák Ján",
    "chief_pay": null,
    "note": "Štartovné",
    "amount": -20,
    "date": "2026-04-01",
    "storno": null,
    "storno_user_id": null,
    "storno_sort_name": null,
    "storno_date": null,
    "storno_note": null,
    "claim": 0
  }
]
```

---

# `Cars` — autá na preteky

Súbor: `endpoints/cars.php`

Preteky s dopravou typu `4` ("Autá", `transport == 4` v `TBL_RACE`) majú vlastný zoznam áut, do ktorých sa ľudia zapisujú. Pravidlá sú prevzaté z webu members (`www/common_race_cars.inc.php`, `www/race_cars_exc.php`), okrem km a financií (tie sú len na webe). Všetky endpointy vyžadujú prihlásenie; verejný `GET /race/{race_id}` dáta o autách neobsahuje.

## Registrácia routes (`init()`)

| Metóda | Cesta                                                    | Handler         | Auth |
| ------ | -------------------------------------------------------- | --------------- | ---- |
| GET    | `/race/{race_id}/cars`                                   | `cars`          | áno  |
| POST   | `/race/{race_id}/cars`                                   | `car_add`       | áno  |
| POST   | `/race/{race_id}/car/{car_id}`                           | `car_edit`      | áno  |
| POST   | `/race/{race_id}/car/{car_id}/delete`                    | `car_delete`    | áno  |
| POST   | `/race/{race_id}/car/{car_id}/enrol`                     | `enrol`         | áno  |
| POST   | `/race/{race_id}/car/{car_id}/person/{person_id}/remove` | `person_remove` | áno  |

`{race_id}`, `{car_id}` a `{person_id}` sú obmedzené na číselné hodnoty (`[0-9]+`). `{person_id}` je id záznamu v aute (`people[].id`), nie id používateľa.

## Pravidlá

- **Dostupnosť:** ak klub ešte nemá aktualizovaný members (v `_tables.php` chýba `TBL_RACE_CARS` alebo `TBL_RACE_CAR_PEOPLE`), všetky tieto endpointy vrátia `404` ("Race cars are not available for this club."). Ostatné endpointy fungujú normálne.
- **Preteky:** musia existovať (inak `404`) a mať `transport == 4` pri zapnutej doprave (`g_enable_race_transport`), inak `400`. Zápisy (všetky `POST`) nesmú byť na zrušené preteky (`RaceUtils::require_race_is_not_cancelled`, `404`).
- **Otvorené (`open`):** prihlášky na preteky ešte nie sú uzavreté — `RaceUtils::get_time_to_registration($race_id) != 0`.
- **Správca pretekov (admin):** `policy_adm`, `policy_regs`, `policy_fin`, `policy_mng_big` alebo vedúci pretekov (`vedouci`). Po uzávierke môže meniť autá len správca, ostatní dostanú `403`.
- **Úprava/zmazanie auta:** vodič alebo ten, kto auto pridal, kým je otvorené; správca vždy. Inak `403`.
- **Odobratie človeka z auta:** kým je otvorené — on sám, ten, kto ho zapísal, vodič alebo tvorca auta, alebo malý tréner pre členov svojej skupiny (`chief_id`); správca vždy. Inak `403`.
- **Zápis do auta:** ktokoľvek prihlásený môže zapísať seba, člena alebo externistu, kým je otvorené; správca aj po uzávierke.
- **Obmedzenia:**
  - člen môže byť v jednom aute na preteky len raz (ako vodič alebo spolujazdec), inak `409`;
  - do plného auta (`occupied >= seats`) sa zapísať nedá, `409`; počet miest sa nedá znížiť pod počet zapísaných, `409`;
  - `seats` je počet voľných miest bez vodiča, `1`–`8`, inak `400`;
  - člen (`driver_user_id`, `user_id`) musí existovať a nesmie byť skrytý (`hidden = 0`), inak `404`;
  - meno externistu sa orezáva o medzery, nesmie byť prázdne (`400`) a skracuje sa na 100 znakov; poznámka sa orezáva a skracuje na 255 znakov;
  - auto aj človek musia patriť k daným pretekom (a autu), inak `404`.
- Mená členov sa vracajú ako "meno priezvisko" (`jmeno prijmeni`), externisti ako uložený text. Text sa ukladá a vracia bez úprav (HTML nie je escapované) — klient ho musí zobrazovať ako text.

## Formát requestov a odpovedí (JSON)

### `GET /race/{race_id}/cars`

**Output:**

```json
{
  "open": true,
  "can_add": true,
  "cars": [
    {
      "id": 3,
      "driver": { "user_id": 12, "name": "Ján Novák" },
      "seats": 3,
      "occupied": 2,
      "note": "Odchod o 7:00 od klubovne",
      "created_by": 12,
      "can_edit": true,
      "people": [
        { "id": 10, "user_id": 15, "name": "Eva Nováková", "added_by": 12, "can_remove": true },
        { "id": 11, "user_id": null, "name": "Peter z Bratislavy", "added_by": 15, "can_remove": false }
      ]
    }
  ]
}
```

| Kľúč                  | Poznámka                                                            |
| --------------------- | ------------------------------------------------------------------- |
| `open`                | prihlášky sú otvorené                                               |
| `can_add`             | používateľ môže pridávať autá a zapisovať ľudí                      |
| `driver.user_id`      | id člena, `null` pre externistu                                     |
| `seats`               | voľné miesta bez vodiča                                             |
| `occupied`            | počet zapísaných spolujazdcov                                       |
| `can_edit`            | používateľ môže auto upraviť/zmazať                                 |
| `people[].id`         | `person_id` pre odobratie                                           |
| `people[].can_remove` | používateľ môže človeka z auta odobrať                              |

---

### `POST /race/{race_id}/cars`

**Input:**

```json
{
  "driver_user_id": 12,
  "seats": 3,
  "note": "Odchod o 7:00 od klubovne"
}
```

| Kľúč             | Povinný | Poznámka                                                    |
| ---------------- | ------- | ----------------------------------------------------------- |
| `driver_user_id` | nie     | vodič je člen; nie spolu s `driver_name`                    |
| `driver_name`    | nie     | vodič je externista; nie spolu s `driver_user_id`           |
| `seats`          | áno     | `1`–`8`                                                     |
| `note`           | nie     | poznámka                                                    |

Ak nie je zadaný `driver_user_id` ani `driver_name`, vodičom je prihlásený používateľ.

**Output:**

```json
{ "id": 3 }
```

---

### `POST /race/{race_id}/car/{car_id}`

**Input:**

```json
{
  "seats": 4,
  "note": "Odchod o 7:30"
}
```

| Kľúč    | Povinný | Poznámka                                     |
| ------- | ------- | -------------------------------------------- |
| `seats` | áno     | `1`–`8`, nie menej ako počet zapísaných      |
| `note`  | nie     | ak chýba, poznámka sa nemení                 |

**Output:** bez tela.

---

### `POST /race/{race_id}/car/{car_id}/delete`

Zmaže auto aj všetkých zapísaných ľudí.

**Input:** bez tela.
**Output:** bez tela.

---

### `POST /race/{race_id}/car/{car_id}/enrol`

**Input:** bez tela (zapíše seba), alebo:

```json
{ "user_id": 15 }
```

```json
{ "name": "Peter z Bratislavy" }
```

| Kľúč      | Povinný | Poznámka                                   |
| --------- | ------- | ------------------------------------------ |
| `user_id` | nie     | zapíše člena; nie spolu s `name`           |
| `name`    | nie     | zapíše externistu; nie spolu s `user_id`   |

**Output:**

```json
{ "id": 10 }
```

---

### `POST /race/{race_id}/car/{car_id}/person/{person_id}/remove`

**Input:** bez tela.
**Output:** bez tela.
