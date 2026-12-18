// angular import
import { Component, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { NgbModalConfig } from '@ng-bootstrap/ng-bootstrap';

// project import
import { SpinnerComponent } from './theme/shared/components/spinner/spinner.component';

@Component({
  selector: 'app-root',
  templateUrl: './app.component.html',
  styleUrls: ['./app.component.scss'],
  imports: [RouterOutlet, SpinnerComponent]
})
export class AppComponent {
  // public props
  title = 'mantis-free-version';

  constructor() {
    // Todos los modales: si no caben en la pantalla, el contenido se desplaza por dentro y el título y los botones
    // quedan siempre a la vista; en celular (menos de 576 px) ocupan la pantalla completa.
    const modales = inject(NgbModalConfig);
    modales.scrollable = true;
    modales.fullscreen = 'sm';
  }
}
