---
id: contacts.panel.contacts
title: Contactos y acuerdos
summary: Qué son las organizaciones, personas, historial, acuerdos y vínculos, qué avisos llegan y qué datos conviene guardar.
category: activities
audience: panel
order: 80
keywords: [contactos, organizaciones, proveedores, tiendas, patrocinadores, personas de contacto, historial, reuniones, llamadas, acuerdos, convenios, descuentos, revisión, recordatorio, aviso, vínculos, archivar, borrar, datos personales, protección de datos, rgpd]
related: [contacts.panel.manage-contacts]
conditions:
  permissions:
    any: ['contacts:contacts.view_any', 'contacts:contacts.manage']
---
**Contactos** guarda con quién se relaciona la asociación fuera de ella: tiendas, proveedores, instituciones, patrocinadores, medios... Está en el menú **Personas → Contactos**, y los acuerdos, en **Acuerdos**, debajo.

Quien tiene permiso para **ver** contactos lo ve todo sin poder cambiarlo. Para anotar, editar, archivar o borrar hace falta el permiso para **gestionar** contactos, y los pasos están en la guía "Anotar y cambiar contactos".

## Organizaciones y personas

Cada organización tiene un **Tipo** (proveedor, tienda, asociación, institución, patrocinador, medio de comunicación u otro) y las **Personas de contacto**: quien atiende a la asociación allí. Se pueden añadir al crear la organización, en la sección **Personas de contacto** del formulario, o más tarde en la pestaña **Personas de contacto** de su página, que es donde se editan después.

La lista se puede filtrar por **Tipo** y por **Estado**.

### Archivada o borrada

Una organización **archivada** deja de salir en la lista por defecto, pero conserva su historial, sus acuerdos y sus vínculos, y se puede desarchivar. Los datos de sus **personas de contacto** no se guardan para siempre: se borran pasado un tiempo. **Borrarla** elimina todo y no se puede deshacer. Al borrar a una persona de contacto se elimina su ficha, y puedes elegir si se quitan también sus datos del historial y de los demás textos.

### Las personas de una organización archivada

Sus datos se borran solos cuando pasa el plazo que la administración elige en **Privacidad** (2 años si nadie lo ha cambiado). El plazo cuenta desde lo último que haya pasado: el día en que se archivó, la última anotación del historial o la última persona añadida. La página de la organización dice a partir de qué día se borrarán.

- **Se borra** su ficha, el texto de las entradas del historial en las que está elegida, y su nombre completo, su correo y su teléfono de los demás textos. No se puede deshacer.
- **Del correo y los teléfonos de esa organización** se quita solo lo que sea de una persona. Lo que tengan en su ficha dos o más personas distintas, como el teléfono de la centralita, es de la organización y se queda, igual que los demás números, aunque no quede nadie en ella. Si no se puede saber qué cifras son suyas, no se tocan, y **el sitio no te avisa**: después de la fecha del borrado, abre la organización y mira sus teléfonos. Pasa lo mismo con un teléfono de otro país escrito sin su prefijo en una nota, un acuerdo o el historial.
- **El correo y los teléfonos de las demás organizaciones no se tocan**, aunque coincidan con los de la persona. Las que están en uso no pierden cómo contactar con ellas, y las archivadas esperan a que se cumpla su propio plazo.
- **Se queda** la organización, con sus acuerdos y sus vínculos.
- **Se borran todas a la vez o ninguna**. Si una falla, las de esa organización esperan a la noche siguiente. La administración ve el fallo en la página **Errores**.
- **Para que no pase**, desarchívala: deja de contar. Si la vuelves a archivar, empieza de cero. Una anotación o una persona nueva también vuelven a empezar la cuenta, para todas las de la organización. Cambiar una ficha que ya estaba no.
- **La fecha nunca se adelanta** al quitar cosas: borrar la última anotación o a la última persona la deja como estaba. Una anotación cuenta desde el día en que se escribe, aunque lleve una fecha posterior.
- Las que ya estaban archivadas antes de que existiera este borrado cuentan desde la primera noche con él, no desde antes.

Si la persona también tiene ficha en una organización sin archivar, **esa ficha se queda** con los datos que tenga. Los textos cambian en todas las organizaciones, también en las que están en uso: se quita lo que ya no esté en ninguna otra ficha. Por ejemplo:

- Si en la ficha borrada tenía otro correo, ese correo antiguo se quita de las notas y del historial de la organización en uso.
- Si no tiene ninguna otra ficha, su nombre completo, su correo y su teléfono se quitan de todos los textos que la nombren.

Cuando es la persona quien pide el borrado, o lo haces tú a mano, su correo y su teléfono sí se quitan de todas las organizaciones, como se explica más abajo.

## Historial

La pestaña **Historial** de la organización es el cuaderno de la relación: reuniones, llamadas, correos y mensajes. Cada entrada lleva el día, el tipo, la persona (si fue con alguien concreto), el acuerdo al que se refiere (si lo hay) y **Qué se habló**. Guarda quién la escribió.

Anota lo justo para que otra persona de la junta entienda en qué quedó la conversación sin tener que preguntarte.

## Acuerdos

Un acuerdo es un pacto informal con una organización: un descuento, una cesión de espacio, un patrocinio, una colaboración. No es un contrato ni sustituye a uno.

Cada acuerdo tiene un **Tipo**, un **Estado**, fechas opcionales, **Condiciones**, un enlace al documento y un **Responsable**. La organización de un acuerdo no cambia una vez creado. El **Estado** puede ser **Activo**, **En pausa** o **Terminado**.

### Fecha de revisión y aviso

La **Revisión** es el día en que conviene volver a mirar el acuerdo. Cuando llega:

- Se avisa **una sola vez por fecha**, por la campana de la web y por correo (si la persona no ha desactivado la categoría **Revisión de acuerdos** en sus preferencias de correo, aunque también puede recibirlo en el resumen diario).
- Se avisa solo si el acuerdo está **Activo** o **En pausa** y su organización no está archivada.
- Lo recibe el **Responsable**, si sigue pudiendo gestionar contactos. Si no hay responsable, o ya no puede gestionarlos, lo reciben todas las personas que pueden.
- La comprobación se hace cada mañana. Si el aviso no se puede encolar, o no hay nadie que pueda recibirlo, se vuelve a intentar a la mañana siguiente. En los demás casos se envía una sola vez por fecha. Si entretanto el acuerdo se termina, ya no se envía. Si se borra, también desaparecen los avisos que ya habían llegado.

Para dar un acuerdo por revisado, quien gestiona contactos pone una **nueva fecha de revisión**: se avisará de nuevo cuando llegue. Con la misma fecha no vuelve a avisar. En la lista de acuerdos, el filtro **Revisión pendiente** enseña los que ya han llegado a su fecha.

## Vínculos

En la pestaña **Vínculos** puedes relacionar una organización o un acuerdo con otros registros del sitio, como un evento o un torneo: cada vínculo lleva al registro. Solo se muestran los que tú puedes ver.

A veces se ve una línea como "2 vínculos no disponibles". Significa que hay vínculos que tú no puedes ver: el registro es de un módulo que ahora está desactivado, tu cuenta no tiene permiso para verlo o el registro ya no existe. No se muestra qué son para no revelar lo que no te corresponde. Otra persona con más permisos sí los verá.

## Qué datos conviene guardar

Las personas de contacto son terceras personas que no han pedido estar aquí. Guarda lo mínimo útil:

- **Sí**: nombre, cargo, y el correo o teléfono **profesional** con el que contactan con la asociación.
- **Mejor no**: teléfonos o direcciones particulares, datos de salud, ideas políticas o religiosas, opiniones personales sobre alguien, ni nada que no dirías delante de la propia persona.
- **Notas e historial**: hechos y acuerdos, no juicios. Una frase como "prefiere que se le escriba por la mañana" sobra o basta, según el caso.
- Borra o archiva lo que ya no haga falta. Al archivar una organización, los datos de sus personas se borran pasado un tiempo.
- La persona **puede leer** sus notas y las entradas del historial en las que está elegida, si pide una copia de sus datos.

## Cuando alguien pide sus datos o que se borren

El sitio busca a la persona **por su correo**. Si tiene cuenta, solo vale el correo que haya verificado.

**En la copia** salen su ficha, con las notas, y las entradas del historial en las que está elegida como **Persona**. Los nombres completos, correos y teléfonos de otras personas de contacto se cambian por "[otra persona]".

**Al borrar**:

- Su ficha se elimina.
- Las entradas del historial en las que está elegida se quedan con su día y su tipo, pero en vez del texto dicen "Texto retirado". Ya no se pueden editar, solo borrar.
- Si el correo de la organización es el suyo, se quita. Su teléfono se quita también de los de la organización, y los demás números se quedan. Si el correo es el suyo y no hay nadie más en la organización, se quitan todos.
- Si los teléfonos están escritos seguidos y no se puede saber cuál es el suyo, como en `910 612 345 678`, no se tocan. Si lo ha pedido la persona, la petición queda **pendiente de revisar**: mira los teléfonos en la lista de organizaciones (columna **Teléfono**, o **Ver detalles** si la pantalla es estrecha), quita el suyo a mano y, solo después, repite el borrado con su correo. Si lo repites antes de quitarlo, saldrá como borrado aunque el número siga ahí. El buscador de la lista no mira los teléfonos, y para ver las archivadas hay que quitar el filtro **Estado**. Si la borras tú desde aquí, un aviso te dice en qué organización mirar. Para que no pase, separa los teléfonos con una barra: `910 000 000 / 612 345 678`.
- En las demás notas, entradas y acuerdos, su nombre completo, su correo y su teléfono se cambian por "[dato retirado]". El resto del texto se queda.
- Un teléfono corto de otro país, escrito en una nota sin su prefijo, puede ser cualquier otra cosa: `20.12.2026` es una fecha y también un móvil danés. No se toca. Si lo ha pedido la persona, la petición queda **pendiente de revisar** y quien la atiende ve en qué organización mirar y si es en las notas, las personas de contacto, los acuerdos o el historial. Apunta su número antes de borrar, porque la ficha también se borra. Quítalo a mano y, solo después, repite el borrado con su correo. Si la borras tú desde aquí, un aviso te dice dónde mirar.
- Si tenías abierta una ficha que ha cambiado por eso, no se guarda y se te avisa. Recarga la página.

### Correos que usan varias personas

Con el correo general de una tienda no se puede saber quién escribe. Por eso, si varias personas con nombres distintos tienen el mismo correo, o si una ficha tiene marcada la casilla **Este correo lo usan varias personas**, no se entrega ni se borra nada. A quien lo pide se le dice que escriba a la asociación. Quien atiende la petición en **Datos personales** ve cuántas fichas hay y dónde mirar. Si borras una a mano, las de las demás personas siguen ahí, así que al buscar ese correo volverá a salir el mismo aviso.

La casilla se marca sola en las fichas que quedan cuando se borra a una de esas personas o se le cambia el correo. Si creas una ficha con el correo general de la organización, márcala tú, aunque sea la única con ese correo. Al cambiar el correo de una ficha, la casilla se queda como estaba: desmárcala si el nuevo es solo de esa persona.

### Hacerlo a mano

Es lo que toca con un correo compartido o con una ficha sin correo:

1. Comprueba con la persona quién es.
2. Si el correo de la organización es el general y también está en su ficha, marca antes en ella **Este correo lo usan varias personas**. Si no, se quita de la organización, y sus teléfonos también si no hay nadie más en ella.
3. Antes de borrar nada, mira en la pestaña **Historial** las entradas en las que está elegida, por si hay algo que quieras conservar sin sus datos. Después ya no se sabrá cuáles eran.
4. En **Personas de contacto**, elige **Borrar** en su ficha y marca **Borrar también sus datos del historial y de los textos**. Sin esa opción solo se borra la ficha. Un correo que también use otra persona no se quita de los textos.
5. Si tiene ficha en varias organizaciones, repítelo en todas. Hasta que borras la última, los datos que se repiten en sus fichas se quedan en los demás textos. Si solo esa persona usaba el correo, búscalo después en **Datos personales** y borra lo que salga: puede quedar en la organización o en otros textos.
6. Revisa lo que el sitio no toca.

> [!IMPORTANT]
> El sitio no toca nunca:
>
> - **Nombres sueltos**: "Marta" puede ser otra persona. Tampoco un nombre completo o un teléfono que también tenga otra ficha.
> - **El nombre, la web y la dirección de la organización**: si es alguien que trabaja por su cuenta, borra la organización o cámbiale el nombre.
> - **Documentos enlazados** en un acuerdo.

Cuidado con las fichas de nombre genérico, como "Atención al cliente": al borrarlas, esas palabras se quitan también de los demás textos. Es mejor poner el nombre de la persona, o dejar el teléfono y el correo en la organización y no crear la ficha.

## Si algo no sale bien

- **No me llegó el aviso de un acuerdo**: comprueba que está **Activo** o **En pausa**, que tiene fecha de revisión, que su organización no está archivada y que tienes activada la categoría **Revisión de acuerdos** en tus preferencias.
- **No puedo elegir a una persona como responsable**: solo salen quienes pueden gestionar contactos.
