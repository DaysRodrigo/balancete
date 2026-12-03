<?php

it('responds 200 on the health check route', function () {
    $this->get('/up')->assertOk();
});
