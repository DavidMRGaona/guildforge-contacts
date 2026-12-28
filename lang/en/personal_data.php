<?php

declare(strict_types=1);

return [
    // Written in the place of what named somebody
    'removed' => '[removed]',
    'somebody_else' => '[somebody else]',

    'people' => [
        'label' => 'Contact people of other organizations',
        'categories' => [
            'card' => [
                'label' => 'Name, role, email, phone and internal notes about the contact person',
                'purpose' => 'Knowing whom to talk to in the organizations the association deals with.',
            ],
            'history' => [
                'label' => 'Meetings, calls and messages with the contact person',
                'purpose' => 'Remembering what was discussed with each organization.',
            ],
        ],
        'records' => [
            'person' => 'Contact person',
            'entry' => 'History entry',
            'organization' => 'Contact details of an organization',
            'mentions' => 'Other internal texts',
        ],
        'fields' => [
            'organization' => 'Organization',
            'name' => 'Name',
            'role' => 'Role',
            'email' => 'Email',
            'phone' => 'Phone',
            'notes' => 'Internal notes',
            'day' => 'Day',
            'kind' => 'Type',
            'body' => 'What was discussed',
            'mentions' => 'Where you appear',
        ],
        'mentions' => '{1} You are named in :count internal text about other people or organizations. It is not included because it is not about you. If you ask for your data to be erased, your full name, your email and your phone are taken out of it. If some digits may be your number or something else, a person looks at them.|[2,*] You are named in :count internal texts about other people or organizations. They are not included because they are not about you. If you ask for your data to be erased, your full name, your email and your phone are taken out of them. If some digits may be your number or something else, a person looks at them.',
        'notice' => 'Notice',
        'shared' => [
            'copy' => 'We cannot confirm which data is yours with this email. Write to the association to ask for your copy.',
            'erasure' => 'We cannot confirm which data is yours with this email, so nothing is changed. Write to the association so they can look into it. The date is how long they have to answer you (art. 12.3 GDPR).',
            // Only for whoever answers the request, in the panel
            'staff' => '{1} One contact card has this email, and its box "Several people use this email" is ticked. Search for the email in Contacts, without the Status filter to see archived organizations too, and check with the person whether the card is theirs. If it is somebody else\'s, leave it alone. If it is theirs and only they use the email, untick the box and search for it again in "Personal data". If it is theirs and somebody else uses it too, copy or erase their data by hand from the card.|[2,*] :count contact cards have this email. They have different names, or at least one has the box "Several people use this email" ticked. Search for the email in Contacts, without the Status filter to see archived organizations too, and check with the person which cards are theirs. Copy or erase their data by hand from those cards and leave the others alone. If you erase them all and only they used the email, search for it again in "Personal data", because it may still be in other texts.',
        ],
        'doubtful_telephones' => 'The telephones of an organization have some digits that may be your number or part of others, so they are not changed. Before erasing again, the association has to look at the telephones in the list of Contacts, those of archived organizations too, and take yours out by hand. The date is how long they have to answer you (art. 12.3 GDPR).',
        'doubtful_texts' => 'Some internal notes have digits that may be your number without the prefix of your country, or something else such as a date, so they are not changed. Before erasing again, the association has to look at those notes and take your number out by hand if it is there. The date is how long they have to answer you (art. 12.3 GDPR).',
        'doubtful_both' => 'The telephones of an organization and some internal notes have digits that may be your number or something else, so they are not changed. Before erasing again, the association has to look at them in Contacts, those of archived organizations too, and take your number out by hand if it is there. The date is how long they have to answer you (art. 12.3 GDPR).',
        // Only for whoever answers the request, in the panel
        'doubtful_staff' => 'Their number, written without the prefix of the country, may be left in :places. Write the number down before erasing, since their card is erased too. Then look there in Contacts and take it out by hand if it is theirs.',
        'places' => [
            'notes' => 'notes',
            'people' => 'contact people',
            'agreements' => 'agreements',
            'history' => 'history',
            'more' => '{1} and :count more organization|[2,*] and :count more organizations',
        ],
    ],

    'team' => [
        'label' => 'Your work in the contacts of the association',
        'category' => [
            'label' => 'History entries you wrote, agreements you are responsible for and records you linked',
            'purpose' => 'Knowing who looks after each relationship with other organizations.',
        ],
        'records' => [
            'entry' => 'History entry you wrote',
            'agreement' => 'Agreement you are responsible for',
            'link' => 'Record you linked',
        ],
        'fields' => [
            'day' => 'Day',
            'kind' => 'Type',
            'written_at' => 'Written on',
            'status' => 'Status',
            'review_on' => 'Review',
            'linked_at' => 'Linked on',
        ],
    ],
];
