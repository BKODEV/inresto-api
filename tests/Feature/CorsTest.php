<?php

declare(strict_types=1);

/**
 * Sans cache, chaque appel de la tablette était précédé d'un OPTIONS : un
 * aller-retour de plus sur une 4G qui coupe les connexions inactives.
 */
it('autorise le navigateur à garder la requête de contrôle en cache', function () {
    config(['cors.allowed_origins' => ['https://resto.example.test']]);

    $this->call('OPTIONS', '/api/tables/lot', server: [
        'HTTP_ORIGIN' => 'https://resto.example.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])->assertHeader('Access-Control-Max-Age', '7200');
});
