<?php

/*
| The starter content a setup preset creates (spec 053, FR-023), by the item's
| key in PresetCatalog, and written in the hotel's default language. An existing
| record is recognised by its name in either language, so a renamed item would
| be created a second time. The same keys as lang/ar/setup.php.
*/

return [
    'room_type' => [
        'single' => ['name' => 'Single', 'description' => 'A room for one guest.'],
        'double' => ['name' => 'Double', 'description' => 'A room for two with a double bed.'],
        'twin' => ['name' => 'Twin', 'description' => 'A room for two with two single beds.'],
        'family' => ['name' => 'Family', 'description' => 'A room for two adults and two children.'],
        'standard_single' => ['name' => 'Standard Single', 'description' => 'A standard room for one guest.'],
        'standard_double' => ['name' => 'Standard Double', 'description' => 'A standard room for two with a queen bed.'],
        'deluxe' => ['name' => 'Deluxe', 'description' => 'A larger room for two with a king bed.'],
        'junior_suite' => ['name' => 'Junior Suite', 'description' => 'A suite for two adults and one child.'],
        'deluxe_room' => ['name' => 'Deluxe Room', 'description' => 'A room for two adults and one child with a king bed.'],
        'family_room' => ['name' => 'Family Room', 'description' => 'A room for two adults and two children.'],
        'suite' => ['name' => 'Suite', 'description' => 'A suite for up to four guests.'],
        'villa' => ['name' => 'Villa', 'description' => 'A villa for up to six guests.'],
        'dorm_mixed' => ['name' => 'Dorm bed – mixed', 'description' => 'One bed in a shared mixed dorm.'],
        'dorm_female' => ['name' => 'Dorm bed – female only', 'description' => 'One bed in a shared female-only dorm.'],
        'private_double' => ['name' => 'Private Double', 'description' => 'A private room for two with a double bed.'],
        'private_twin' => ['name' => 'Private Twin', 'description' => 'A private room for two with two single beds.'],
        'studio' => ['name' => 'Studio', 'description' => 'A studio for two with a queen bed.'],
        'one_bedroom' => ['name' => 'One-bedroom apartment', 'description' => 'One bedroom for two adults and one child.'],
        'two_bedroom' => ['name' => 'Two-bedroom apartment', 'description' => 'Two bedrooms for four adults and two children.'],
        'beach_hut' => ['name' => 'Beach hut', 'description' => 'A simple hut for two on the beach, with shared bathrooms.'],
        'family_hut' => ['name' => 'Family hut', 'description' => 'A hut for two adults and two children, with shared bathrooms.'],
        'chalet' => ['name' => 'Chalet', 'description' => 'A chalet for two adults and one child with its own bathroom.'],
        'bedouin_tent' => ['name' => 'Bedouin tent', 'description' => 'A large tent for a group of up to six.'],
    ],

    // HotelOperationalDefaults gives every hotel the first two teams, with their
    // cleaning, inspection and maintenance categories.
    'team' => [
        'housekeeping' => ['name' => 'Housekeeping', 'description' => 'Cleaning and inspecting rooms.'],
        'maintenance' => ['name' => 'Maintenance', 'description' => 'Repairs and upkeep.'],
        'front_desk' => ['name' => 'Front Desk', 'description' => 'Reception and guest requests.'],
        'front_office' => ['name' => 'Front Office', 'description' => 'Reception, concierge and guest requests.'],
        'guest_experience' => ['name' => 'Guest Experience', 'description' => 'Activities, excursions and guest events.'],
    ],

    'task_category' => [
        'housekeeping' => [
            'cleaning' => ['name' => 'Cleaning', 'description' => 'Cleaning a room.'],
            'inspection' => ['name' => 'Inspection', 'description' => 'Checking a cleaned room.'],
            'laundry' => ['name' => 'Laundry', 'description' => 'Guest and hotel laundry.'],
            'turndown' => ['name' => 'Turndown', 'description' => 'Evening turndown service.'],
            'bed_change' => ['name' => 'Bed change', 'description' => 'Changing a dorm bed between guests.'],
            'linen_change' => ['name' => 'Linen change', 'description' => 'Fresh linen and towels.'],
            'shared_bathrooms' => ['name' => 'Shared bathrooms', 'description' => 'Cleaning the shared bathrooms and showers.'],
        ],
        'maintenance' => [
            'maintenance' => ['name' => 'Maintenance', 'description' => 'Fixing something that is broken.'],
            'preventive_maintenance' => ['name' => 'Preventive maintenance', 'description' => 'Planned checks and servicing.'],
            'pool_and_grounds' => ['name' => 'Pool & grounds', 'description' => 'Pools, gardens and outdoor areas.'],
            'appliance_check' => ['name' => 'Appliance check', 'description' => 'Kitchen and appliance checks.'],
            'beach_and_grounds' => ['name' => 'Beach & grounds', 'description' => 'The beach, shades and outdoor areas.'],
            'power_and_water' => ['name' => 'Power & water', 'description' => 'Generator, solar panels and water tanks.'],
        ],
        'front_desk' => [
            'guest_request' => ['name' => 'Guest request', 'description' => 'Something a guest asked for.'],
        ],
        'front_office' => [
            'guest_request' => ['name' => 'Guest request', 'description' => 'Something a guest asked for.'],
            'concierge' => ['name' => 'Concierge', 'description' => 'Bookings and help for guests.'],
        ],
        'guest_experience' => [
            'activity_setup' => ['name' => 'Activity setup', 'description' => 'Getting an activity ready.'],
            'excursion' => ['name' => 'Excursion', 'description' => 'Running a trip off site.'],
        ],
    ],

    'staff_role' => [
        'front_desk' => ['name' => 'Front Desk', 'description' => 'Reservations, check-in and check-out, and guests.'],
        'housekeeper' => ['name' => 'Housekeeper', 'description' => 'Cleaning rooms and updating their status.'],
        'maintenance_technician' => ['name' => 'Maintenance Technician', 'description' => 'Repairs, and taking rooms out of order.'],
        'supervisor' => ['name' => 'Supervisor', 'description' => 'Front desk work plus running tasks and teams.'],
        'guest_experience' => ['name' => 'Guest Experience', 'description' => 'Activities, bookings and recommendations.'],
    ],

    'activity_category' => [
        // `description_<preset>` replaces the description in that preset.
        'dining' => [
            'name' => 'Dining',
            'description' => 'Breakfast, meals and drinks.',
            'description_resort' => 'Restaurants, meals and drinks.',
            'description_camp' => 'The camp restaurant, meals and drinks.',
        ],
        'local_tours' => ['name' => 'Local tours', 'description' => 'Trips and tours nearby.'],
        'airport_transfer' => ['name' => 'Airport transfer', 'description' => 'Rides to and from the airport.'],
        'city_tours' => ['name' => 'City tours', 'description' => 'Guided tours of the city.'],
        'meeting_rooms' => ['name' => 'Meeting rooms', 'description' => 'Rooms for meetings and events.'],
        'spa_and_wellness' => ['name' => 'Spa & wellness', 'description' => 'Treatments, massages and wellness.'],
        'water_sports' => ['name' => 'Water sports', 'description' => 'Diving, snorkelling and boats.'],
        'excursions' => ['name' => 'Excursions', 'description' => 'Trips off site.'],
        'kids_club' => ['name' => 'Kids club', 'description' => 'Activities for children.'],
        'fitness' => ['name' => 'Fitness', 'description' => 'Gym and classes.'],
        'walking_tours' => ['name' => 'Walking tours', 'description' => 'Guided walks around town.'],
        'social_events' => ['name' => 'Social events', 'description' => 'Get-togethers for guests.'],
        'pub_crawls' => ['name' => 'Pub crawls', 'description' => 'Evenings out with other guests.'],
        'grocery_delivery' => ['name' => 'Grocery delivery', 'description' => 'Groceries brought to the apartment.'],
        'snorkelling_and_diving' => ['name' => 'Snorkelling & diving', 'description' => 'Reef trips, gear and dive centres.'],
        'desert_safaris' => ['name' => 'Desert safaris', 'description' => 'Jeep and camel trips into the desert and canyons.'],
        'bedouin_evenings' => ['name' => 'Bedouin evenings', 'description' => 'Bonfires, Bedouin dinners and stargazing.'],
    ],
];
