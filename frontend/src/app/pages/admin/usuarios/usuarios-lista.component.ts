import { Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';

import { CanDirective } from 'src/app/core/auth/can.directive';
import { AuthService } from 'src/app/core/auth/auth.service';
import { Paginado, erroresDe } from 'src/app/core/api';
import { AdminService, UsuarioFila } from '../admin.service';
import { PaginacionComponent } from '../paginacion.component';
import { AccionComponent } from 'src/app/shared/accion.component';
import { DialogoService } from '../../../shared/dialogo.service';

@Component({
  selector: 'app-usuarios-lista',
  imports: [AccionComponent, CanDirective, FormsModule, RouterLink, PaginacionComponent],
  templateUrl: './usuarios-lista.component.html'
})
export class UsuariosListaComponent {
  private dialogo = inject(DialogoService);
  private admin = inject(AdminService);
  protected auth = inject(AuthService);

  pagina = signal<Paginado<UsuarioFila> | null>(null);
  busqueda = '';
  mensaje = signal<{ tipo: 'success' | 'danger'; texto: string } | null>(null);

  constructor() {
    const texto = inject(Router).getCurrentNavigation()?.extras.state?.['mensaje'];
    if (texto) {
      this.mensaje.set({ tipo: 'success', texto });
    }
    this.cargar(1);
  }

  cargar(page: number): void {
    this.admin.usuarios(page, this.busqueda).subscribe((p) => this.pagina.set(p));
  }

  async restablecer(usuario: UsuarioFila): Promise<void> {
    const acepta = await this.dialogo.confirmar(
      `La contraseña de ${usuario.name} regresará a la genérica y se cerrarán sus sesiones. Al entrar tendrá que cambiarla.`,
      { titulo: 'Restablecer contraseña', aceptar: 'Restablecer' }
    );
    if (!acepta) {
      return;
    }
    this.admin.restablecerContrasena(usuario.id).subscribe({
      next: (r) => {
        this.mensaje.set({ tipo: 'success', texto: r.message });
        this.cargar(this.pagina()?.current_page ?? 1);
      },
      error: (e: HttpErrorResponse) => this.mensaje.set({ tipo: 'danger', texto: erroresDe(e).mensaje })
    });
  }

  async eliminar(usuario: UsuarioFila): Promise<void> {
    if (!(await this.dialogo.confirmar(`¿Eliminar al usuario ${usuario.name}? Esta acción no se puede deshacer.`, { peligro: true }))) {
      return;
    }
    this.admin.eliminarUsuario(usuario.id).subscribe({
      next: (r) => {
        this.mensaje.set({ tipo: 'success', texto: r.message });
        this.cargar(this.pagina()?.current_page ?? 1);
      },
      error: (e: HttpErrorResponse) => this.mensaje.set({ tipo: 'danger', texto: erroresDe(e).mensaje })
    });
  }
}
