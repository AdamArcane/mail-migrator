<?php

namespace App\Support;

class MicrosoftImapFolders extends GoogleImapFolders
{
    protected const HOST = MicrosoftOAuth::HOST;
}
