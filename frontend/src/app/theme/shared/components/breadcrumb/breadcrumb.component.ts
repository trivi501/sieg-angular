import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterModule } from '@angular/router';
import { filter } from 'rxjs';

import { NavigationItem, rutaMenu } from 'src/app/theme/layouts/admin-layout/navigation/navigation';

/**
 * Ruta de migas sobre cada pantalla: Inicio › área › opción del menú. El título de la pantalla lo pone la propia
 * pantalla con <app-encabezado>; aquí solo va la ubicación dentro del menú (también en detalles y formularios).
 */
@Component({
  selector: 'app-breadcrumb',
  imports: [RouterModule],
  templateUrl: './breadcrumb.component.html',
  styleUrl: './breadcrumb.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class BreadcrumbComponent {
  private router = inject(Router);

  /** Área (desplegable) y opción del menú de la pantalla actual. */
  readonly migas = signal<NavigationItem[]>([]);
  /** La URL es exactamente la de la opción (si no, la opción se muestra como enlace). */
  readonly exacta = signal(false);

  constructor() {
    this.actualizar(this.router.url);
    this.router.events
      .pipe(
        filter((e) => e instanceof NavigationEnd),
        takeUntilDestroyed()
      )
      .subscribe((e) => this.actualizar((e as NavigationEnd).urlAfterRedirects));
  }

  private actualizar(url: string) {
    const ruta = rutaMenu(url).filter((n) => n.type !== 'group');
    const opcion = ruta[ruta.length - 1];
    this.migas.set(opcion && opcion.breadcrumbs !== false ? ruta : []);
    this.exacta.set(!!opcion && url.split(/[?#]/)[0] === opcion.url);
  }
}
