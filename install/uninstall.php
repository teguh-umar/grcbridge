<?php

function plugin_grcbridge_uninstall()
{
    foreach (\GlpiPlugin\Grcbridge\RightDefinition::names() as $right) {
        ProfileRight::deleteProfileRights([$right]);
    }

    return true;
}
