<?php

namespace App\Ai\Prompts;

use Attribute;

/**
 * Marks a section whose text carries hotel or guest values: names, the
 * hotel's persona wording, memories, the activity on offer, what the hotel
 * sent first. The live instruction leak check compares a reply only with
 * the text the platform wrote, so these sections are left out of it
 * (spec 042, research R5): a reply may repeat a guest's name or the hotel's
 * greeting. GuardrailInventoryTest fails by name for a section that carries
 * such values without it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class TurnText {}
