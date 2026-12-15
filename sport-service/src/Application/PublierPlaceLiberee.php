<?php
namespace App\Application;

interface PublierPlaceLiberee
{
    public function publier(PlaceLiberee $evenement): void;
}
