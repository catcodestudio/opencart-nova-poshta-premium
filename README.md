# Nova Poshta Premium for OpenCart 4.x

Nova Poshta shipping integration for OpenCart 4.x merchants. Free download with optional Pro license that unlocks premium automation.

**Status:** v1.3.3 — production. Licence checked on the CatCode server, all premium features properly gated. Checkout block appearance is themeable (accent colour, corner radius, light/dark/auto) and renders cleanly on the stock OpenCart `basic` theme.

## Free features (no license required)

The checkout part of the module:

- Connection to Nova Poshta with an API key (encrypted at rest), Test Connection button
- City search and branch / parcel-locker selection right in the cart (**storefront checkout picker** injected on `</body>`)
- Local cache of cities and branches with a weekly background sync — instant suggestions, the checkout keeps working while the Nova Poshta API is down
- Delivery cost: a flat amount or the live Nova Poshta tariff by cart weight and value (`InternetDocument.getDocumentPrice`)
- uk-ua + en-gb language files, Latin → Cyrillic transliteration of the recipient name
- **Themeable checkout block** — accent colour, corner radius (0–28px) and Light / Dark / Auto theme (Appearance section); `Auto` inherits the storefront's Bootstrap variables
- Setup / Re-install button reruns DB+events+cron registration idempotently

## Pro features (require valid license)

License key purchased separately from https://catcode.com.ua/modules/opencart-nova-poshta-premium/ — **₴2 490, one-time purchase, perpetual licence** (no yearly fees). 7-day trial from the settings page.

- **Waybill (TTN) creation** — automatically when the order reaches the configured status, including a status change made by hand in the order; waybills the API could not take are queued and retried
- **Shipments log** in admin: 25 per page, search by order number, waybill, name or phone, status filter
- **Printing** of waybills, markings A4 and Zebra 100×100 and delivery notes — one document or a batch, with checkboxes from the shipments and orders lists
- **COD reconciliation** — auto-attach `BackwardDelivery` on cash-on-delivery orders; daily payout sync against NP `getDocumentList` (BackwardDeliverySum + MoneyTransferNumber tracked per shipment)
- **Status polling cron** (hourly) — batch `TrackingDocument.getStatusDocuments` keeps the shipments log live
- **Return TTN** — one-click return label via `AdditionalServiceGeneral.save` with refusal-of-delivery reason
- **Outbound webhooks** — HMAC-SHA256 signed POST on status change, exponential backoff retry (5/10/20/40 min)
- Multi-warehouse sender (configurable per geo-zone/category)

Waybills created earlier stay visible in the shipments log on any edition, to view and track.

## Compatibility

- OpenCart 4.0.2 – 4.1.x (4.2+ Tasks API not required)
- PHP 8.1+ (PHP 8.5 deprecation warnings defensively `ob_clean`-ed)
- MySQL 5.7+ / MariaDB 10.3+

## License

Proprietary. **₴2 490, one-time purchase, perpetual licence** — no subscription or renewals. Sold per-domain via catcode.com.ua.

## Install (dev)

1. Upload `build/nova_poshta_premium.ocmod.zip` via Admin → Extensions → Installer.
2. Activate via Admin → Extensions → Extensions → Shipping → Install.
3. Open the extension's Edit page and click **Setup / Re-install** — this creates DB tables and registers events + cron jobs.
4. Paste NP API key, click **Test Connection**, save.
5. Search Sender City → pick Warehouse → save.
6. Set Status, sort order, optional auto-TTN order status trigger.

## Project layout

```
upload/
  install.json
  admin/
    controller/
      shipping/nova_poshta.php
      extension/nova_poshta_premium/shipment.php
    model/...
    view/template/
      shipping/nova_poshta.twig
      extension/nova_poshta_premium/shipment_list.twig
    language/{en-gb,uk-ua}/...
  catalog/
    controller/extension/nova_poshta_premium/
      checkout.php       # AJAX search + picker session state
      events.php         # footerInject, orderAdded, orderHistoryAdded
      cron.php           # pollStatus, dispatchWebhooks, licenseCheck
    model/shipping/nova_poshta.php   # getQuote() — calls NP API with cart weight+value
    view/javascript/nova_poshta_premium/picker.js
  system/library/nova_poshta/
    client.php           # HTTP wrapper, quote(), trackStatus() helpers
    crypto.php           # XOR-based at-rest obfuscation
build/                   # zipped .ocmod.zip output (gitignored)
build.ps1                # Compress-Archive helper
```

## Changelog


### 1.3.3
- Cash on delivery for a ФОП / company sender: when Nova Poshta answers «Післяплата недоступна» for the money transfer, the waybill is created with «Контроль оплати» (AfterpaymentOnGoodsCost) instead. The COD sum syncs back from it too.
- That answer is no longer taken for an API outage (it used to pause the API calls).
- Cargo description is cut to 100 characters (Nova Poshta rejects 125 with «Description too long»).

### 1.3.2
- API key is hidden in settings: the page shows only its first and last characters. Leave the field empty to keep the saved key, type a new one to replace it, or tick «Remove the saved key».
- Licence key is hidden in the «Try Pro» window the same way; an empty field re-checks the saved key.
- Branch list of a big city (Kyiv, Lviv) comes in one request and no longer stays empty on the first pick: while Nova Poshta is busy the field says «loading» and the list appears by itself.
- The «Buy» link opens the module page in the admin language.

### 1.3.1
- After the 7-day trial the settings page says the trial has ended and offers to buy a licence.
- Without a licence the waybill settings (sender profile, contact person, phone, automatic waybill status) show nothing stored, and saving the page keeps them as they were.

### 1.3.0
- Free / Pro: Free — оформлення замовлення (підключення за API-ключем, вибір міста й відділення в кошику, кеш міст і відділень, розрахунок вартості доставки, uk/en і транслітерація, вигляд блоку). Pro — створення ТТН (автоматично за статусом замовлення і зі зміни статусу в замовленні), журнал відправлень, друк ТТН, маркувань і видаткових накладних (по одному й пакетом), накладений платіж, зворотні ТТН, автостатуси, вебхуки, кілька складів.
- Без ліцензії в налаштуваннях, на сторінці «Відправлення» і в меню друку списку замовлень — пояснення і кнопка «Спробувати Pro» (7 днів безкоштовно). Уже створені ТТН видно в журналі для перегляду й відстеження.

### 1.2.34
- Друк галочками зі списку «Відправлення» і зі списку замовлень: ТТН, маркування A4, маркування Zebra 100×100, видаткові накладні за нашим шаблоном. PDF приходить від Нової Пошти, API-ключ у браузер не потрапляє.
- Замовлення без ТТН показуються окремо, решту можна надрукувати однією кнопкою. За раз до 100 документів; кілька документів одразу доступні в Pro, по одному друкується без ліцензії.
- Сторінка «Відправлення» російською; поля пошуку на телефоні 16 px.

### 1.2.33

- Updates keep the settings from this version on. Before updating to this version, note the settings and the licence key, or replace the files over FTP without uninstalling.

### 1.2.31

- City directory: the settings page now loads the full Nova Poshta city list by itself, with progress, and says so when Nova Poshta did not answer; no cron is needed for it.

### 1.2.30

- Cities: a city missing from the local directory is now fetched from Nova Poshta even when the search matches other places by region (Kyiv, Lviv, Mykolaiv, Ternopil could not be picked in a shop without a full city sync, so branches and the rate stayed empty).

### 1.2.29

- Блок «Доставка Новою Поштою» на оформленні замовлення: у заголовку знак Нової Пошти (SVG із novaposhta.ua вбудовано в модуль, без зовнішніх запитів) замість іконки-вантажівки.
- На телефоні (до 575 px) у полях «Місто» і «Відділення або поштомат» прибрано декоративні іконки праворуч — довга назва відділення більше не обрізається через них. На ПК іконки лишились.
- Прибрано рожеву плашку «✓ Місто — Відділення» під полями: обране місто й відділення і так видно в полях. Відділення, як і раніше, зберігається в замовленні.
- Поле «Відділення»: клік або фокус на заповненому полі показує всі відділення міста, обране підсвічене й прокручене в зону видимості, а не лише один збіг з поточним текстом; фільтр вмикається, коли покупець починає вводити (текст обраного відділення виділяється й замінюється введеним). Закриття списку після вибору і кліку поза ним — без змін.
- Налаштування, «Ліцензія Преміум»: формулювання виправлено на безстрокову ліцензію (разова покупка) — для OpenCart ліцензія назавжди.
- Налаштування: на безкоштовній версії без ключа — лише «Безкоштовна версія». Якщо ключ збережено, поруч видно, який саме (перші й останні 4 символи), що з ним (сервер не прийняв / ще не перевірявся), і кнопку, щоб його прибрати.
- «Відправлення Нової Пошти»: сторінки по 25 замість «останніх 200» однією таблицею; пошук за номером замовлення, ТТН, ПІБ або телефоном і фільтр за статусом; статус — назвою без технічного коду (помилка ТТН і черга — окремою назвою з причиною під нею); «Отримувач» — ПІБ і телефон, місто й відділення — окремою колонкою; колонка з кнопкою зворотної ТТН має заголовок «Дії» і з'являється лише коли є що робити.
- Налаштування: якщо в магазині поле «Телефон» на оформленні приховане або необов'язкове (OpenCart 4.0.2+, Налаштування → Опції), модуль попереджає, що телефон отримувача потрібен для ТТН, і дає посилання на налаштування.

### 1.2.28

- Магазин більше не лягає разом з API Нової Пошти. Коли API не відповідає, кожен крок оформлення, що
  звертався до нього, чекав 15 с, а кілька таких запитів одночасно займали всі PHP-процеси хостингу — і
  висли вітрина й адмінка (на стенді з 5 процесами PHP: 8 покупців одночасно — головна сторінка 13–16 с). Тепер запит до API
  обмежений 3 с на з'єднання і 6 с на відповідь (8–15 с лише для довідників і крону), а після трьох
  збоїв поспіль модуль 5 хвилин не звертається до API взагалі й працює зі збереженими даними; потім один
  запит перевіряє, чи API ожило. Збоєм вважаються таймаут, відмова з'єднання, відповідь 5xx, сторінка
  замість JSON і «тимчасово недоступно»; звичайні відмови API («місто не знайдено») — ні. Уже після першого збою вартість доставки і ТТН на кроці «Підтвердити замовлення» не чекають на API (останній тариф / черга ТТН), тож перший покупець на початку збою чекає ~7 с, наступні — ~1 с (до оновлення — 46–61 с кожен; заміри на стенді).
- Відділення: якщо список міста застарів (старший за 7 днів), а API не відповідає, показується збережений
  список — раніше порожній, і замовлення не оформлювалось. Список тепер завантажується посторінково:
  у Києві понад 500 відділень і поштоматів, і хвіст списку раніше не приходив.
- Накладений платіж на автоматичній ТТН в OpenCart 4.0.2+ не додавався: метод оплати там зберігається як
  JSON (`cod.cod`), а перевірка шукала поле `payment_code`. Виправлено. Сума накладеного платежу — сума
  замовлення без доставки (доставку отримувач платить Новій Пошті), тобто з урахуванням купонів,
  сертифікатів і податків, а не сума цін товарів.
- Штатний чекаут OpenCart 4.0.2+ / 4.1: OpenCart наприкінці кожного запиту записує сесію цілком — ту копію,
  яку прочитав на початку. Запит віджета, що чекав на API (до 6–8 с під час збою), затирав «Зберегти дані»,
  зроблене за цей час, і замовлення приходило з порожніми ім'ям, email і телефоном. Тепер запити віджета
  перечитують сесію після звернення до API й дописують лише свої поля, а вибране відділення записується в
  сесію одразу. «Підтвердити замовлення» і крок оплати чекають, поки відділення збережеться (раніше
  замовлення, підтверджене в ці секунди, лишалось без відправлення й без ТТН).
- OpenCart 4.0.2+ / 4.1: після «Зберегти дані» вибір способу оплати міг показати «Shipping method required!»
  (живий тариф вимкнено, місто введене вручну, збій API). Перезбереження способу доставки запускалось
  паралельно з оновленням блоку підтвердження, і те затирало список способів доставки в сесії. Тепер
  перезбереження йде після всіх запитів чекауту, по одному, і повторюється, якщо ядро відмовило.
- Щотижнева синхронізація міст також оновлює відділення 14 популярних міст, міста відправника і міст,
  куди магазин відправляв за останні 60 днів, — вони є в довіднику, коли API нема.
- Вартість доставки (коли увімкнено розрахунок через API): модуль запам'ятовує останній тариф Нової Пошти
  для маршруту й ваги і під час збою показує його, а якщо його ще нема — вартість із налаштувань.
  Оформлення замовлення не блокується.
- Автостворення ТТН: якщо API не відповідає, відправлення стає «У черзі на ТТН» замість
  «Помилка ТТН: … timed out», а покупець не чекає на підтвердженні замовлення. Черга обробляється
  щогодинним кроном і при відкритті сторінки «Відправлення» (до 2 діб). Місто й відділення, введені
  вручну під час збою, при повторі зіставляються з довідником.
- Налаштування: банер «API Нової Пошти не відповідає з …» з поясненням, що робить магазин, і лічильник
  ТТН у черзі. «Перевірити підключення» перевіряє API одразу, навіть під час паузи. Збережені відділення
  й контакт відправника не зникають зі списків, коли API повертає порожнє.
- Віджет у чекауті не чекає відповіді сервера довше 12 с — далі пропонує ввести місто й відділення вручну.

### 1.2.27

- Список відділень, що приходить уже після того, як покупець почав вводити номер, тепер одразу
  з'являється у відкритому списку. Раніше меню лишалось намальованим з порожнього списку — з одним
  пунктом «Використати: «Відділення …»» — доки покупець не введе ще щось. На сторінці CatCode One Page
  Checkout так бувало щоразу, коли відділення друкували, поки сторінка ще зберігала контакти: запит
  відділень чекає своєї черги. Відповідь для міста, яке покупець уже змінив, більше не перезаписує
  список нового міста.

### 1.2.26

- Виправлено помилку ліцензійного модуля на вітрині OpenCart: вона обривала весь прогін крону
  OpenCart 4 (завдання після неї — щотижнева синхронізація міст, звірка післяплати, а також завдання
  ядра й інших модулів — не виконувались) і могла вимкнути Pro-функції (автооновлення статусів ТТН,
  вебхуки, звірка післяплати) при дійсній ліцензії.
- Куплена ліцензія лишає Pro назавжди. Пробний ключ діє рівно 7 днів від старту.

### 1.2.25

- CatCode One Page Checkout: віджет іноді не з'являвся — Нова Пошта обрана, а вибору міста й відділення
  немає. Віджет чекав коду методу в `#input-shipping-code`, а One Page пише його туди лише після того, як
  сервер прийняв збереження. Перші запити віджета (відновлення вибору) йшли паралельно з першим розрахунком
  доставки One Page; OpenCart записує сесію цілком наприкінці кожного запиту, тож список розрахованих методів
  інколи губився і збереження методу відповідало «Потрібний спосіб доставки!» — код не приходив ніколи.
  Тепер віджет дивиться на перемикач, який обрав покупець (`cc_shipping_method`), реагує на кожне
  перемальовування списку методів, а свої запити на One Page запускає після того, як чекаут вишикував їх у
  власну чергу. Та сама правка — в Укрпошті 1.2.7 і ROZETKA Delivery 1.1.6 (оновлювати разом).

### 1.2.24

- Віджет ховає й заповнює штатні поля адреси лише тоді, коли обрано саму Нову Пошту. Для кур'єра,
  самовивозу чи іншого методу поля адреси знову видимі й з тим, що вводив покупець (заглушки
  «Україна» / «Відділення перевізника» прибираються), обов'язкові поля перевіряє ядро, а кнопка
  підтвердження чекає, доки справжню адресу збережено. Раніше в кур'єрське замовлення йшла адреса-заглушка.
  Та сама логіка — в Укрпошті 1.2.6 і ROZETKA Delivery 1.1.5 (оновлювати разом).
- Запасне зіставлення області (якщо сервер не визначив) більше не бере першу зону країни, коли назви
  зон магазину кирилицею.

### 1.2.23

- Прихована форма адреси більше не отримує індекс-заглушку «00000»: поле лишається порожнім, заглушка
  пишеться лише для країни, де індекс обов'язковий (налаштування країни в магазині). Інші способи
  доставки, що рахують ціну за індексом (зони кур'єрської доставки), читали «00000» як справжній
  індекс покупця і ховали свій метод.

### 1.2.22

- Область у замовленні визначає сервер. OpenCart 4 створює замовлення при першому показі блоку
  підтвердження, а потім переписує його із сесії (editOrder) при кожному оновленні — і повертав
  у замовлення засів прихованої форми адреси: «Автономна Республіка Крим» для київського
  відділення (замовлення, де адресу збережено до вибору міста). Тепер після addOrder і після
  кожного editOrder модуль сам записує місто, відділення й область: область береться зі свого
  довідника міст НП за Ref міста, зіставляється із зонами магазину транслітерацією (Київ і
  Севастополь — окремими зонами-містами), а без однозначного збігу `shipping_zone_id` = 0 і
  назва області НП текстом — випадкова зона не підставляється. Подія editOrder реєструється
  кнопкою «Setup» або сама при першому відкритті чекауту після оновлення файлів.
- Тариф перераховується на сервері після вибору відділення: `setSelection` переоцінює вже
  обраний метод Нової Пошти й оновлює його в сесії, тож сума замовлення правильна навіть там,
  де тема чи однокроковий чекаут не перезберігає метод доставки.
- Вибір міста/відділення більше не губиться на однокроковому чекауті. OpenCart записує сесію
  цілком наприкінці кожного запиту, і паралельний register.save / shipping_method.save, що
  стартував до `setSelection`, повертав стару сесію: без обраного міста (у замовлення йшов
  запасний тариф, без чернетки ТТН) або з ПОПЕРЕДНІМ містом (обрали Київ — у замовленні Львів).
  Тепер `setSelection` дублює вибір у cookie, прив'язану до id сесії, і модуль відновлює з неї
  останній вибір перед котируванням і записом замовлення.
- Чернетка відправлення створюється й тоді, коли місто обрано вже після створення замовлення, а
  при зміні перевізника порожня чернетка (без ТТН) прибирається.

### 1.2.21

- Заглушка області в прихованому полі адреси більше не «перша зона країни». Стандартний список зон
  України починається з «Avtonomna Respublika Krym» / «Cherkas'ka Oblast'», і цей засів доїжджав
  до замовлення щоразу, коли область міста НП не знайшла відповідника в зонах магазину
  (наприклад, список зон російською або змінений вручну). Тепер заглушка — Київ.

### 1.2.20

- Вартість доставки перераховується після вибору відділення. Віджет відкривається вже після
  вибору перевізника, тож збережена ядром котировка рахувалась без міста отримувача — у
  замовлення йшов запасний фіксований тариф з налаштувань, а не жива ставка Нової Пошти.
  `setSelection` тепер скидає кеш котировок, а віджет перезапитує і перезберігає метод
  (повертаючи обраний спосіб оплати, який ядро при цьому гасить), тож змінюється сума
  замовлення, а не лише напис у списку.

### 1.2.19

- Працює на CatCode One Page Checkout (маршрут `extension/cc_onepage/checkout`) так само, як на
  штатному чекауті: віджет міста/відділення монтується, стартова адреса засівається, вибране
  відділення потрапляє в адресу замовлення і в чернетку ТТН. Раніше перевірка маршруту пускала
  лише `checkout/checkout`, і на однокроковому чекауті блоку НП не було.
- На One Page Checkout віджет більше не відновлює метод доставки/оплати після `register.save`
  паралельно з самим чекаутом (той робить це у своїй черзі): через перегони список оплат
  порожнів із «Потрібний спосіб доставки!».
- OpenCart 4.1: вибір відділення падав з `Unknown column 'name'` (назви зон у 4.1 живуть у
  `zone_description`), і область у сесійній адресі не підставлялась. Зони тепер читаються
  через модель ядра `localisation/zone` — однаково на 4.0 і 4.1.

### 1.2.18

- API-ключ і ліцензійний ключ шифруються AES-256-CBC з HMAC замість XOR-циклу (антивіруси
  хостингів видаляли `crypto.php`); збережені раніше ключі читаються без повторного введення.

### 1.2.17

- Зворотна ТТН більше не падає на валідації Нової Пошти: у запиті бракувало підтипу
  причини повернення (`SubtypeReason`), а відділення підставлялось у `ReturnAddressRef`,
  яке чекає адресу контрагента, а не відділення. Тепер шлється `SubtypeReason` +
  `RecipientWarehouse`, а перед створенням модуль питає `CheckPossibilityCreateReturn`
  і показує відповідь перевізника замість сирої помилки.


### 1.2.16
- **Live rate calculation is now opt-in and off by default.** Until now the module
  always replaced the merchant's cost with the carrier tariff from
  `InternetDocument.getDocumentPrice` as soon as an API key and a sender city were
  configured — stores that wanted "paid to the carrier on pickup" had no way to turn
  that off, and the cost field (previously labelled *Fallback shipping cost*) looked
  like it was being ignored. Pricing now has a **Live rate calculation via API**
  switch, defaulting to off for both fresh installs and upgrades; the cost field is
  what checkout shows, and the API tariff is used only when the switch is on
  (still falling back to that field if Nova Poshta does not answer).
- **A zero shipping cost no longer reads as "free delivery".** When the cost comes
  out at 0 the method is now labelled *(оплата при отриманні)* and priced
  *за тарифами перевізника* instead of showing `0 ₴` — the suffix goes on the
  method name as well, because the order totals row reuses it verbatim.
- **Fixed: an empty pink chip hung under the picker until a warehouse was chosen.**
  The summary line is toggled with the `hidden` attribute, but `.np-summary`
  declared `display:inline-flex`, which outranks the user-agent `[hidden]` rule —
  so the styled-but-empty element stayed on screen.

### 1.2.4
- Fixed: city search failed with an SQL syntax error on stores running the **PDO** database driver (`DB_DRIVER = pdo`). On that driver OpenCart's `escape()` returns a bound placeholder rather than an escaped string, so appending a `%` wildcard inside the quotes produced `LIKE :0%`. Wildcards now go through `escape()` as part of the value, which is correct on both `mysqli` and `pdo`. Warehouse lookup was unaffected, which is why the failure looked like an API key problem.

### 1.2.3
- Fixed: city search returned "nothing found" on hosts without the PHP `mbstring` extension. `mb_strtolower` / `mb_substr` are now called only when available, with UTF-8 safe fallbacks — warehouse lookup was unaffected, which made the failure look like an API key problem.

### 1.2.1
- Verified clean rendering on the stock OpenCart 4.1.x `basic` theme (default appearance, `Auto` block theme).
- Repository synced to the production codebase (git was previously lagging at 1.1.0 while 1.2.x shipped to the marketplace).
- Docs reconciled with the implemented feature set.

### 1.2.0
- Themeable checkout block: configurable accent colour, corner radius (0–28px) and Light / Dark / Auto theme (admin → Appearance). `picker.js` is driven by `--np-*` CSS variables; `Auto` inherits the site's `--bs-*` palette.

### 1.1.0
- Licence checked on the CatCode server; all premium features properly gated.

## Implemented since early dev

Sender Counterparty + Contact Person config, HMAC-signed license verify, city/warehouse caching with weekly cron sync, COD reconciliation, and one-click return labels are all wired up (see Free / Pro feature lists above).

## Build

```powershell
.\build.ps1
# Produces build/nova_poshta_premium.ocmod.zip ready for marketplace upload.
```
