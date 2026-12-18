<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /** La raíz no muestra la página de Laravel: lleva al inicio de sesión. */
    public function test_la_raiz_lleva_al_inicio_de_sesion(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertRedirect('/admin/login');
        $this->get('/mmwebo')->assertNotFound();
    }
}
