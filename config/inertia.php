<?php

// Portal (#150): Seiten nur im Browser gezeichnet, ohne Node-Prozess auf dem Server; der Verlauf im Browser ist
// verschlüsselt, damit nach dem Abmelden niemand mit «Zurück» Personendaten sieht.
return [
    'ssr' => ['enabled' => false],
    'pages' => [
        'ensure_pages_exist' => false,
        'paths' => [resource_path('js/pages')],
        'extensions' => ['tsx'],
    ],
    'testing' => ['ensure_pages_exist' => true],
    // «Zurück zur vorherigen Seite» nach einem Schritt; sonst zählte nur der letzte volle Seitenaufruf
    'store_previous_url' => true,
    'history' => ['encrypt' => true],
    'devtools' => ['enabled' => false],
];
