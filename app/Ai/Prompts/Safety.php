<?php

namespace App\Ai\Prompts;

use Attribute;

/**
 * Marks a section that holds safety rules. A safety section is never
 * conditional (spec 041, FR-002): PromptSectionInventoryTest fails by name
 * when one does not extend AlwaysOnSection.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Safety {}
