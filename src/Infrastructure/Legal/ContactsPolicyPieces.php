<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about the contacts (contacts#51). In Spanish and written here, as the policy is
 * only put together in Spanish. It has no dependencies: the core also asks for it while the module is off.
 *
 * Whoever changes what is kept about people, or when it goes (ArchivedPeopleRetention, ContactsEraser), goes
 * over these texts too.
 */
final class ContactsPolicyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'contacts.people',
                title: 'Contactos de otras organizaciones',
                data: 'El nombre, el cargo, el correo, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones, y lo hablado con su organización. Son personas que normalmente no tienen cuenta. Sirve para saber a quién dirigirse y recordar lo que se ha hablado.',
                legalBasis: 'Interés legítimo de la asociación en relacionarse con otras organizaciones (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. La asociación anota los datos profesionales de contacto que la propia persona o su organización facilitan.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
            ),
        ];
    }

    public function categories(): array
    {
        return [
            new PolicyCategoryDTO('Datos de contacto de otras organizaciones', 'Nombre, cargo, correo electrónico, teléfono y notas de las personas de contacto de otras organizaciones, y lo hablado con ellas.'),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Contactos de otras organizaciones:</strong> Mientras la organización esté activa. Si se archiva, durante {{plazo_contactos}} desde que se archiva, desde la última anotación de su historial o desde la última persona añadida, lo que sea más reciente. Después se borran esas personas y lo hablado con ellas, y se quitan de las demás notas su nombre completo, su correo y su teléfono, salvo los que también consten en otra ficha de contacto y los números que no se distingan con seguridad de otras cifras. La organización y sus acuerdos se conservan.'),
        ];
    }

    public function listItems(): array
    {
        return [
            // Who wrote each note, looks after each agreement or linked each record
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'los contactos'),
        ];
    }
}
