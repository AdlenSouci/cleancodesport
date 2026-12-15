<?php
namespace App\Application;

interface PublierCoursAnnule
{
    public function publier(CoursAnnule $evenement): void;
}
