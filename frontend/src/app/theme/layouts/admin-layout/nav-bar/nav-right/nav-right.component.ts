// angular import
import { Component, DestroyRef, output, inject, input, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { Router, RouterModule } from '@angular/router';

// project import
import { SharedModule } from 'src/app/theme/shared/shared.module';
import { AuthService } from 'src/app/core/auth/auth.service';
import { Notificacion, TicketsService } from 'src/app/pages/tickets/tickets.service';
import { TemaService } from 'src/app/core/tema.service';
import { EjercicioService } from 'src/app/core/ejercicio.service';

// icon
import { IconService } from '@ant-design/icons-angular';
import {
  BankOutline,
  BellOutline,
  BgColorsOutline,
  CalendarOutline,
  CheckOutline,
  EyeOutline,
  FontSizeOutline,
  LayoutOutline,
  LockOutline,
  LogoutOutline,
  MoonOutline,
  UserOutline
} from '@ant-design/icons-angular/icons';

/** Cada cuánto se consultan las notificaciones (tickets de soporte). */
const CADA_MS = 60_000;

@Component({
  selector: 'app-nav-right',
  imports: [SharedModule, RouterModule, DatePipe],
  templateUrl: './nav-right.component.html',
  styleUrls: ['./nav-right.component.scss']
})
export class NavRightComponent {
  private iconService = inject(IconService);
  private tickets = inject(TicketsService);
  private router = inject(Router);
  protected auth = inject(AuthService);
  protected tema = inject(TemaService);
  protected ejercicio = inject(EjercicioService);

  // public props
  styleSelectorToggle = input<boolean>();
  readonly Customize = output();

  notificaciones = signal<Notificacion[]>([]);
  /** Tickets de soporte y avisos del taller vehicular (al área y al taller). */
  readonly PERMISOS_AVISOS = ['tickets-index', 'vehiculos-solicitar', 'vehiculos-mantenimiento'];

  // constructor
  constructor() {
    this.iconService.addIcon(
      ...[LockOutline, LogoutOutline, UserOutline, BellOutline, BgColorsOutline, BankOutline, MoonOutline, EyeOutline, FontSizeOutline, LayoutOutline, CheckOutline, CalendarOutline]
    );
    this.ejercicio.cargar();

    if (this.auth.can(this.PERMISOS_AVISOS)) {
      this.consultar();
      const temporizador = setInterval(() => this.consultar(), CADA_MS);
      inject(DestroyRef).onDestroy(() => clearInterval(temporizador));
    }
  }

  private consultar(): void {
    if (!this.auth.isAuthenticated()) {
      return;
    }
    this.tickets.notificaciones().subscribe({ next: (r) => this.notificaciones.set(r.unread), error: () => undefined });
  }

  /** Marca la notificación como leída y abre su ticket (o el expediente del taller, si es un aviso del taller). */
  abrir(n: Notificacion): void {
    this.tickets.marcarLeida(n.id).subscribe(() => {
      this.notificaciones.update((lista) => lista.filter((x) => x.id !== n.id));
      if (n.url) {
        this.router.navigateByUrl(n.url);
      } else if (n.ticket_id) {
        this.router.navigate(['/tickets', n.ticket_id]);
      }
    });
  }

  /** Iniciales para el avatar: "JUAN PÉREZ" → "JP". */
  iniciales(nombre: string): string {
    return nombre
      .split(/\s+/)
      .filter((p) => p && !p.endsWith('.'))
      .slice(0, 2)
      .map((p) => p[0])
      .join('')
      .toUpperCase();
  }
}
