<?php

declare(strict_types=1);

return [
    // Written in the place of what named somebody
    'removed' => '[dato retirado]',
    'somebody_else' => '[otra persona]',

    'people' => [
        'label' => 'Personas de contacto de otras organizaciones',
        'categories' => [
            'card' => [
                'label' => 'Nombre, cargo, email, teléfono y notas internas de la persona de contacto',
                'purpose' => 'Saber a quién dirigirse en las organizaciones con las que se relaciona la asociación.',
            ],
            'history' => [
                'label' => 'Reuniones, llamadas y mensajes con la persona de contacto',
                'purpose' => 'Recordar lo que se ha hablado con cada organización.',
            ],
        ],
        'records' => [
            'person' => 'Persona de contacto',
            'entry' => 'Entrada del historial',
            'organization' => 'Datos de contacto de una organización',
            'mentions' => 'Otros textos internos',
        ],
        'fields' => [
            'organization' => 'Organización',
            'name' => 'Nombre',
            'role' => 'Cargo',
            'email' => 'Email',
            'phone' => 'Teléfono',
            'notes' => 'Notas internas',
            'day' => 'Día',
            'kind' => 'Tipo',
            'body' => 'Qué se habló',
            'mentions' => 'Dónde apareces',
        ],
        'mentions' => '{1} Se te nombra en :count texto interno sobre otras personas u organizaciones. No se incluye porque no trata de ti. Si pides el borrado, se quitan de él tu nombre completo, tu email y tu teléfono.|[2,*] Se te nombra en :count textos internos sobre otras personas u organizaciones. No se incluyen porque no tratan de ti. Si pides el borrado, se quitan de ellos tu nombre completo, tu email y tu teléfono.',
        'notice' => 'Aviso',
        'shared' => [
            'copy' => 'No podemos confirmar qué datos son tuyos con este email. Escribe a la asociación para pedir tu copia.',
            'erasure' => 'No podemos confirmar qué datos son tuyos con este email, así que no se cambia nada. Escribe a la asociación para que lo revise. La fecha es el plazo que tiene para responderte (art. 12.3 del RGPD).',
        ],
        'doubtful_telephones' => 'Los teléfonos de una organización llevan unas cifras que pueden ser tu número o parte de otros, así que no se tocan. Todo lo demás se borra. Antes de repetir el borrado, la asociación tiene que mirar los teléfonos en la lista de Contactos, también los de las organizaciones archivadas, y quitar el tuyo a mano. La fecha es el plazo que tiene para responderte (art. 12.3 del RGPD).',
    ],

    'team' => [
        'label' => 'Tu trabajo en los contactos de la asociación',
        'category' => [
            'label' => 'Entradas del historial que escribiste, acuerdos de los que eres responsable y registros que vinculaste',
            'purpose' => 'Saber quién lleva cada relación con otras organizaciones.',
        ],
        'records' => [
            'entry' => 'Entrada del historial que escribiste',
            'agreement' => 'Acuerdo del que eres responsable',
            'link' => 'Registro que vinculaste',
        ],
        'fields' => [
            'day' => 'Día',
            'kind' => 'Tipo',
            'written_at' => 'Escrita el',
            'status' => 'Estado',
            'review_on' => 'Revisión',
            'linked_at' => 'Vinculado el',
        ],
    ],
];
