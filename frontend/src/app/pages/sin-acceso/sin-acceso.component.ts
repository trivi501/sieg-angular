import { Component } from '@angular/core';
import { RouterLink } from '@angular/router';

import { AccionComponent } from 'src/app/shared/accion.component';

@Component({
  selector: 'app-sin-acceso',
  imports: [AccionComponent, RouterLink],
  template: `
    <div class="card">
      <div class="card-body sieg-vacio">
        <h4 class="sieg-titulo">Sin acceso</h4>
        <p>No tienes permiso para ver esta sección. Si lo necesitas, pídelo al administrador del sistema.</p>
        <a routerLink="/inicio" class="btn btn-primary" appAccion="Ir al inicio" icono="home"></a>
      </div>
    </div>
  `
})
export class SinAccesoComponent {}
