<?php

namespace App\Modules;

use RuntimeException;

/** Modul, Adresse oder Steckbrief abgewiesen (#8); die Meldung ist für die Konsole bestimmt und enthält keine Geheimnisse. */
final class ModuleRejected extends RuntimeException {}
