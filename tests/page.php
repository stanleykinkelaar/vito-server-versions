<?php

use App\Plugins\PluginPage;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;

/**
 * The plugin's own page. Vito's PluginPage wraps it as JSON in Vito's page; older versions send it as it is.
 */
function page(TestResponse $response): TestResponse
{
    $response->assertOk();

    return class_exists(PluginPage::class)
        ? TestResponse::fromBaseResponse(new Response($response->viewData('page')['props']['html']))
        : $response;
}
