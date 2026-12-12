<?php

namespace App\Push;

enum PushResult
{
    /** Message accepté par le service de push. */
    case Sent;

    /** Jeton périmé ou inconnu (application désinstallée, données effacées) : l'appareil est à oublier. */
    case InvalidToken;
}
