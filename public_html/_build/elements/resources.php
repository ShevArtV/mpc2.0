<?php

return [
    // Ресурс контактов больше не пакуется как vehicle — он создаётся/резолвится
    // в resolvers/4systemsettings.php (зависит от настройки mpc_contacts_page_alias:
    // дефолтный 'contacts', привязка к существующему ресурсу или создание нового).
    // «Типы страниц» создаёт resolvers/1resources.php: ей нужен класс mpcTypeCollection.
];
