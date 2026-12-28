<?php

declare(strict_types=1);

return [
    'navigation' => [
        'contacts' => 'Contacts',
        'agreements' => 'Agreements',
    ],

    'model' => [
        'organization' => [
            'singular' => 'organization',
            'plural' => 'Contacts',
        ],
        'person' => [
            'singular' => 'contact person',
            'plural' => 'contact people',
        ],
        'interaction' => [
            'singular' => 'history entry',
            'plural' => 'history entries',
        ],
        'agreement' => [
            'singular' => 'agreement',
            'plural' => 'Agreements',
        ],
    ],

    'pages' => [
        'create_organization' => 'New organization',
        'edit_organization' => 'Edit organization',
        'view_organization' => 'Organization',
        'create_agreement' => 'New agreement',
        'edit_agreement' => 'Edit agreement',
        'view_agreement' => 'Agreement',
    ],

    'sections' => [
        'data' => 'Organization details',
        'contact' => 'How to get in touch',
        'people' => 'Contact people',
        'people_description' => 'Optional. Add whoever deals with the association at this organization. Afterwards they are managed in the "Contact people" tab of its page.',
    ],

    'fields' => [
        'name' => 'Name',
        'type' => 'Type',
        'status' => 'Status',
        'website' => 'Website',
        'email' => 'Email',
        'email_is_shared' => 'Several people use this email',
        'phone' => 'Phone',
        'address' => 'Address',
        'notes' => 'Notes',
        'role' => 'Position',
        'people_count' => 'People',
        'title' => 'Title',
        'organization' => 'Organization',
        'kind' => 'Type',
        'starts_on' => 'Start date',
        'ends_on' => 'End date',
        'review_on' => 'Review',
        'responsible' => 'Person in charge',
        'document_url' => 'Link to the document',
        'conditions' => 'Terms',
    ],

    'filters' => [
        'type' => 'Type',
        'status' => 'Status',
        'kind' => 'Type of agreement',
        'review_due' => 'Review due',
    ],

    'hints' => [
        'email_is_shared' => 'Tick it if it is the general email of the organization. That way nobody who writes from it receives or erases the data of this person.',
        'person_notes' => 'The person can read these notes if they ask for a copy of their data. Do not write data about other people here.',
        'body' => 'If you choose a person, they will be able to read this text if they ask for a copy of their data.',
        'review_on' => 'When the agreement should be looked at again. A notice is sent once per date. Setting a new one is how you say "I have reviewed it".',
        'responsible' => 'Only people with permission to manage contacts.',
        'responsible_lost' => ':name can no longer manage contacts. The review notices go to everybody who can. Choose somebody else if you want one person in charge again.',
        'responsible_lost_option' => ':name (no permission)',
        'document_url' => 'Secure link (https) to the signed document or to the folder it is in.',
    ],

    'changed' => [
        'title' => 'Not saved',
        'body' => 'Somebody has changed or deleted this data since you opened it. Copy what you need and reload the page to see how it is now.',
    ],
    'validation' => [
        'responsible' => 'Choose somebody who can manage contacts.',
        'document_url' => 'The link must start with https://.',
    ],

    'enums' => [
        'type' => [
            'supplier' => 'Supplier',
            'shop' => 'Store',
            'association' => 'Association',
            'institution' => 'Institution',
            'sponsor' => 'Sponsor',
            'media' => 'Media outlet',
            'other' => 'Other',
        ],
        'status' => [
            'active' => 'Active',
            'archived' => 'Archived',
        ],
        'interaction_kind' => [
            'meeting' => 'Meeting',
            'call' => 'Call',
            'email' => 'Email',
            'message' => 'Message',
            'other' => 'Other',
        ],
        'agreement_kind' => [
            'discount' => 'Discount',
            'space' => 'Use of a space',
            'sponsorship' => 'Sponsorship',
            'collaboration' => 'Collaboration',
            'other' => 'Other',
        ],
        'agreement_status' => [
            'active' => 'Active',
            'paused' => 'Paused',
            'ended' => 'Ended',
        ],
    ],

    'actions' => [
        'archive' => 'Archive',
        'unarchive' => 'Unarchive',
        'archive_heading' => 'Archive the organization',
        'archive_description' => 'It will no longer show in the list by default. The organization, its agreements and its links are kept, and you can unarchive it whenever you want.',
        'unarchive_heading' => 'Unarchive the organization',
        'unarchive_description' => 'It will show in the list by default again.',
        'archived' => 'Organization archived',
        'unarchived' => 'Organization unarchived',
        'delete_confirmation_check' => 'I understand this cannot be undone',
    ],

    'archived_people' => [
        'archived' => 'Archived.',
        'from' => 'The data of its contact people will be deleted from :date on.',
        'next_night' => 'The data of its contact people will be deleted next night.',
        'some_day' => 'The data of its contact people will be deleted once the period chosen in "Privacy" is over, which cannot be read now.',
        'everywhere' => 'It is also taken out of the history and of the other texts, and it cannot be recovered.',
        'how_to_avoid' => 'Each new note or person starts the count again. If you unarchive it, it stops.',
    ],

    'delete' => [
        'organization_heading' => 'Delete the organization',
        'organization_description' => 'The organization will be deleted with all its people, its history, its agreements and its links, and it cannot be recovered. If you only want to stop seeing it in the list, archive it: everything is kept, except the data of its people, which is deleted after some time.',
        'organization_check' => 'I understand that its people, history, agreements and links will be deleted too, and that it cannot be undone',
        'person_heading' => 'Delete the contact person',
        'person_description' => 'Their card will be deleted. Their history entries are left without a chosen person, and the texts that name them do not change, unless you tick the first option.',
        'person_everywhere' => 'Also delete their data from the history and the texts',
        'person_everywhere_hint' => 'Empties the history entries where they are chosen and takes their full name, email and phone out of the other texts. If some digits may be their number or something else, they are not changed and we tell you where to look. If the email of the organization is theirs, it is removed too, and so are all the phones of the organization if nobody else is there. If it is the general email, first mark on their card that several people use it. Choose this option if they have asked for their data to be erased.',
        'person_doubtful_title' => 'Look at the telephones by hand',
        'person_doubtful_body' => 'The person has been deleted, but the telephones of :organizations have some digits that may be their number or part of others. They have not been changed: look at them and take out theirs if it is still there.',
        'person_doubtful_texts_title' => 'Look at the notes by hand',
        'person_doubtful_texts_body' => 'The person has been deleted, but there are digits that may be their number without the prefix of the country, or something else such as a date, in :places. They have not been changed: look at them and take their number out if it is still there.',
        'person_check' => 'I understand that they will be deleted for good and that it cannot be undone',
        'agreement_heading' => 'Delete the agreement',
        'agreement_description' => 'The agreement will be deleted with its terms, dates and links, and it cannot be recovered. If it is no longer in force, mark it as ended: it is kept.',
        'agreement_check' => 'I understand that it will be deleted for good and that it cannot be undone',
    ],

    'interaction' => [
        'occurred_on' => 'Day',
        'kind' => 'Type',
        'person' => 'Person',
        'author' => 'Author',
        'body' => 'What was discussed',
        'body_erased' => 'Text removed',
        'no_person' => 'Nobody in particular',
        'agreement' => 'Agreement',
        'no_agreement' => 'No agreement in particular',
    ],

    'relation_managers' => [
        'people' => [
            'title' => 'Contact people',
            'create' => 'Add person',
            'empty_state' => 'No contact people',
            'empty_state_description' => 'Add whoever deals with the association at this organization.',
        ],
        'interactions' => [
            'title' => 'History',
            'create' => 'Add entry',
            'empty_state' => 'No history entries',
            'empty_state_description' => 'Write down meetings, calls and messages, so the relationship does not depend on anybody\'s memory.',
            'delete_heading' => 'Delete the history entry',
            'delete_description' => 'It will be deleted for good and cannot be recovered.',
        ],
        'agreements' => [
            'title' => 'Agreements',
            'create' => 'Add agreement',
            'empty_state' => 'No agreements',
            'empty_state_description' => 'Write down here what is agreed with this organization and when it should be reviewed.',
        ],
    ],

    'agreement_review' => [
        'section' => 'Contacts',
        'label' => 'Agreement reviews',
        'subject' => 'Agreement',
        'description' => 'Notice when the review date of an agreement arrives, for whoever manages it.',
        'notice' => 'It is time to review the agreement ":agreement" with :organization (:date)',
        'mail' => [
            'subject' => 'It is time to review the agreement ":agreement"',
            'greeting' => 'Hello, :name',
            'body' => 'The agreement ":agreement" with :organization has reached its review date (:date).',
            'hint' => 'Review it and, if it is still running, set a new review date: that is how you say you have looked at it.',
            'action' => 'See the agreement',
        ],
    ],

    'links' => [
        'title' => 'Links',
        'singular' => 'link',
        'plural' => 'links',
        'record' => 'Record',
        'type' => 'Type',
        'date' => 'Date',
        'link' => 'Link record',
        'link_heading' => 'Link a record',
        'link_description' => 'Choose what type of record you want to link and search for it.',
        'record_type' => 'Type of record',
        'record_id' => 'Record',
        'record_id_hint' => 'Only the records you can see are listed.',
        'submit' => 'Link',
        'linked' => 'Record linked',
        'already_linked' => 'That record was already linked',
        'unavailable' => 'That record is not available',
        'not_allowed' => 'You cannot link records',
        'delete' => 'Remove',
        'delete_heading' => 'Remove the link',
        'delete_description' => 'The link is removed. The linked record does not change.',
        'deleted' => 'Link removed',
        'empty_state' => 'No links',
        'empty_state_description' => 'Link events, tournaments and other records of the site related to this contact.',
        // Neutral on purpose: never the type or title of what cannot be seen
        'unavailable_count' => '{1} :count link not available|[2,*] :count links not available',
    ],
];
