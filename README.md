# Contactos

Módulo de [GuildForge](https://github.com/DavidMRGaona/guildforge) para llevar los contactos de la asociación. Solo existe en el panel: no añade páginas públicas.

## Qué hace

- **Organizaciones** (proveedores, tiendas, instituciones, patrocinadores, medios...) con sus datos de contacto. Se pueden **archivar** (se conserva todo, salvo los datos de sus personas, que se borran pasado un plazo) o **borrar** (se borran también sus personas, historial, acuerdos y vínculos; pide doble confirmación).
- **Personas de contacto** de cada organización.
- **Historial** de la relación: reuniones, llamadas, correos y mensajes, con su autor.
- **Acuerdos** informales con una organización: tipo, estado (activo, en pausa, terminado), fechas opcionales, condiciones, enlace https al documento, responsable y **fecha de revisión**. La organización de un acuerdo no cambia una vez creado.
- **Vínculos** con registros de otros módulos y del core (eventos, torneos...) mediante el contrato de registros vinculables del core. Los vínculos a registros que quien mira no puede ver, o de módulos desactivados, se ocultan y solo se cuenta cuántos hay.

Aparece en **Personas → Contactos**, con **Acuerdos** como entrada hija.

## Ayuda

Dos guías en el centro de ayuda del panel: `contacts.panel.contacts` (qué es cada cosa, avisos, vínculos y datos personales; para quien tiene alguno de los permisos del módulo, y se enlaza desde sus páginas) y `contacts.panel.manage-contacts` (los pasos para crear y cambiar; solo con `contacts.manage`).

## Permisos

Ningún rol los recibe por defecto: la administración los marca en el editor de roles.

| Permiso | Para qué |
|---|---|
| `contacts.view_any` («Ver los contactos») | Ver organizaciones, personas, historial, acuerdos y vínculos, sin poder cambiarlos. |
| `contacts.manage` («Gestionar los contactos») | Crear, editar, archivar y borrar todo lo anterior, y vincular registros. También decide quién puede ser responsable de un acuerdo y quién recibe los avisos de revisión. |

## Aviso de revisión de acuerdos

- Categoría de correo opcional `contacts.agreement-review` («Revisión de acuerdos»): campana del sitio y correo, apta para el resumen diario. Cada persona puede desactivarla en sus preferencias.
- Comando programado `contacts:send-agreement-reviews`, cada día a las 07:00 en la zona horaria de visualización del sitio.
- Avisa **una vez por fecha de revisión** de los acuerdos activos o en pausa de organizaciones no archivadas. Lo recibe el responsable si aún puede gestionar contactos; si no, todas las personas con ese permiso. Poner una nueva fecha de revisión es la forma de dar el acuerdo por revisado.
- Entrega: se reintenta en la siguiente ejecución si no se pudo encolar o nadie podía recibirlo; en los demás casos se envía una vez por fecha, y no se envía si el acuerdo se termina o se borra antes. La cola solo lleva el id del acuerdo: el título se lee al entregar.

## Datos personales

Dos fuentes del contrato de datos personales del core (`docs/modules/personal-data.md`):

| Fuente | Qué cubre | Al borrar |
|---|---|---|
| `contacts.people` | Personas de contacto y su historial, el correo y el teléfono de una organización cuando son de una persona, y lo que las nombra en los demás textos. Se buscan por el correo, con cuenta (solo verificado) o sin ella | Se borra la ficha y se vacía el texto de sus entradas. En los demás textos, su nombre completo, correo y teléfono pasan a "[dato retirado]" |
| `contacts.team` | Entradas escritas, acuerdos a cargo y vínculos creados por una cuenta | Se quita la cuenta y se queda el resto |

- **Correo compartido** (`contacts_people.email_is_shared`, o personas con nombres distintos y el mismo correo): no se exporta ni se borra nada. La respuesta es `needsReview()` en los dos casos: la persona recibe un motivo neutro y quien atiende la petición, una nota aparte con cuántas fichas hay y dónde mirarlas, sin nombres ni correos. Queda un aviso en el registro, sin el correo. La marca se pone sola en las fichas que quedan cuando una de ellas se borra o cambia de correo, y solo la quita una persona, con la casilla.
- **Desde el panel**, al borrar una persona se puede quitar también de su historial y de los demás textos (`ContactsEraser::eraseCard()`).
- **Teléfonos sin nada que los separe** (`TelephoneRun`): de `910 000 000 612 345 678` se quita solo el suyo. Si las cifras se pueden leer de otra manera, como en `910 612 345 678`, el campo no se toca y hay que mirarlo a mano: quien lo pide recibe el motivo y la petición queda pendiente de revisar (`needsReview()` con `restErased`, porque todo lo demás se borra), el panel avisa a quien borra, y en el registro quedan los ids de las organizaciones, nunca el número. Lo mismo con un número pegado a otro o escrito con huecos de más de tres espacios. Un número corto de otro país (`+376 812 345`) se busca también sin él. En los teléfonos de las organizaciones se quita si a su lado solo hay números enteros, y si no, queda por revisar. En los textos no se quita nunca, porque pueden ser otra cosa (`20.12.2026` es una fecha y un móvil danés): queda por revisar igual que los teléfonos dudosos, con una nota para quien atiende que dice en qué organizaciones y en qué textos (`PlacesToLookAt`), nunca el número ni el texto. El cero que solo se marca dentro del país vale con él y sin él: `+46 (0)8 123 456` es `+46 8 123 456` (`dialledFromAbroad()`, menos en Italia y los pocos países que sí lo marcan desde fuera). Si la ficha dice el cero y no el país (`08 123 456`), se busca también como se marca desde cualquier otro. Dos números en una ficha con una raya en medio se leen por separado. Si solo hay un espacio, nadie sabe dónde acaba el primero: ninguno se quita y el campo queda por revisar. Detrás de `ext.` nunca hay un número suyo, tenga las cifras que tenga (hasta ocho): se deja y queda por revisar.
- **Lo que nadie más tiene**: un nombre o un teléfono que también está en otra ficha no se busca en los textos, ni un nombre dentro de otro más largo de otra ficha.
- Todo lo que guarda el panel pasa por `ContactsWriter`: un formulario abierto antes de un borrado no se guarda, y una cuenta anonimizada no vuelve a quedar como autora ni como responsable.
- Si se retira un nombre del título de un acuerdo, se olvidan sus avisos, sus líneas del resumen diario y sus silencios (`AgreementMailSubject::forget()`), en la misma transacción.
- El título que tiene ahora un acuerdo silenciado lo da `AgreementMailSubjectTitleSource` (core#1229), solo a quien puede ver los contactos.

### Personas de organizaciones archivadas

Comando programado `contacts:erase-archived-people`, cada día a las 03:30 en la zona horaria de visualización del sitio. Borra a las personas de las organizaciones archivadas cuando pasa el plazo `archived_contacts` de la página "Privacidad" del core (`docs/modules/retention-policy.md`), que se lee en cada pasada. Si no se puede leer, no borra nada.

- **Desde cuándo cuenta**: `contacts_organizations.last_movement_at`, que guarda lo último que ha pasado en una organización archivada: el archivado, una anotación o una persona añadida. Lo escriben los modelos, solo hacia delante: borrar una anotación o a una persona no adelanta nada, y desarchivar lo vacía. Una anotación cuenta desde el día en que se escribe, aunque lleve una fecha posterior. Ese día cuenta entero, en la zona de visualización. `ArchivedPeopleRetention` es la única que calcula el día del borrado, para la tarea y para lo que dice el panel.
- **Las que ya estaban archivadas** lo tienen vacío: la primera pasada apunta su propio momento, así que cuentan desde entonces y nunca se borra antes de tiempo.
- **Qué borra**: lo mismo que `contacts.people` en fichas, historial y textos, las de cada organización juntas o ninguna (`ContactsEraser::eraseArchived()`), en una sola transacción con todas sus filas bloqueadas desde el principio y en el orden de siempre (`HeldRows`). **Del correo y los teléfonos de las organizaciones**, solo los de la archivada, y solo lo que es de esa persona: nunca se vacía el campo entero, y las demás organizaciones no se tocan, en uso o archivadas (`ContactsOfSubject::ofArchivedCard()`). Lo que tienen dos o más personas distintas es de la organización y se queda. Se resuelve una sola vez, con todas las fichas aún presentes: con alguna ya borrada, lo compartido parecería de quien queda. El borrado que pide la persona, o el del panel, sigue quitándolos de todas. Con las filas ya bloqueadas vuelve a comprobar que sigue archivada y que el plazo ha pasado.
- **Si una ficha falla**, se quedan todas las de esa organización y se reintenta la noche siguiente. Las demás organizaciones siguen. El fallo sale en la página "Errores" del core como `ArchivedPeopleNotErasedException`, y el registro dice la organización y la clase, el código y el sitio de la causa, nunca su mensaje, que puede llevar nombres, correos o teléfonos.
- **`details_settled`** ya solo se lee. Las versiones anteriores borraban ficha a ficha y apuntaban ahí que lo de la organización ya estaba separado. Una que se quedara a medias entonces lo respeta, para no tomar la centralita por el teléfono de quien queda. Se vacía al añadir a alguien, al archivar o al desarchivar, y la columna se podrá quitar cuando no queden organizaciones así.
- **Teléfonos que no se pueden distinguir**: la orden termina diciendo en cuántas organizaciones hay que mirarlos, y el aviso del registro dice en cuáles. Lo mismo con las notas que llevan un número corto sin su país. Se quitan los de todas las personas a la vez, así que el resultado no depende de quién se borre antes.
- En el registro, solo números e ids.

### Política de privacidad

Lo que la política de privacidad del sitio dice de los contactos está en `src/Infrastructure/Legal/ContactsPolicyPieces.php` (contrato del core `docs/modules/privacy-policy-pieces.md`), solo en castellano y sin `lang/`. **Si cambia qué datos se guardan, cuánto tiempo o quién los ve, hay que repasar ese texto en el mismo cambio.** `tests/Feature/Legal/PrivacyPolicyPiecesTest.php` compara sus frases con lo que hace el código.

## Requisitos

- Core de GuildForge `^3.132.0`.
- PHP 8.5 o superior, Laravel 13 o superior, Filament 5.

En desarrollo: todavía no hay ninguna versión publicada.
