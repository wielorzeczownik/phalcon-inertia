<?php

namespace PhalconInertia;

use Phalcon\Http\Response;
use Phalcon\Mvc\Controller;

/**
 * GET /_inertia/devtools/entries/{id}, added by Devtools::route().
 */
class DevtoolsController extends Controller
{
    /**
     * @param  string  $id
     * @return Response
     */
    public function entryAction($id)
    {
        $devtools = new Devtools;
        $devtools->setDI($this->getDI());
        $entry = $devtools->entry((string) $id);

        $response = new Response;
        $response->setContentType('application/json', 'UTF-8');
        $response->setHeader('Cache-Control', 'no-store');
        if ($entry === null) {
            $response->setStatusCode(404, 'Not Found');
            $entry = '{"message":"Not found."}';
        }

        return $response->setContent($entry);
    }
}
