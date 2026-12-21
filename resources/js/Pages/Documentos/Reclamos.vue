<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import type { Paginado } from '@/types';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Paginacion from '@/Components/Paginacion.vue';
import Vacio from '@/Components/Vacio.vue';
import { fecha, fechaHora, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Fila {
    id: number; rut: string | null; razon_social: string | null; tipo: string; folio: number; monto_total: number;
    fecha_recepcion: string | null; plazo: string | null; dias: number; estado_sii: string; reclamo_codigo: string | null; reclamo_at: string | null;
}
const props = defineProps<{ documentos: Paginado<Fila>; vista: 'en_plazo' | 'respondidos'; reclamos: Record<string, string> }>();
const puede = usePermisos();
const ir = (vista: string) => router.get('/documentos/reclamos', { vista }, { preserveState: true, replace: true });
function responder(d: Fila, codigo: string) {
    if (confirm(`¿Registrar en el SII «${props.reclamos[codigo]}» para ${d.tipo} N° ${d.folio}? No se puede cambiar.`)) {
        router.post(`/documentos/compras/${d.id}/responder`, { codigo }, { preserveScroll: true });
    }
}
</script>

<template>
    <Head title="Aceptar o reclamar" />
    <Encabezado titulo="Aceptar o reclamar" bajada="Documentos recibidos en el SII que aún están dentro de los 8 días para aceptarlos o reclamarlos. Pasado el plazo, el SII los da por aceptados. La conexión con el SII está simulada." />

    <div class="mb-4 flex gap-2" role="tablist">
        <button role="tab" :aria-selected="vista === 'en_plazo'" class="btn" :class="vista === 'en_plazo' ? 'btn-primario' : 'btn-secundario'" @click="ir('en_plazo')">En plazo</button>
        <button role="tab" :aria-selected="vista === 'respondidos'" class="btn" :class="vista === 'respondidos' ? 'btn-primario' : 'btn-secundario'" @click="ir('respondidos')">Respondidos</button>
    </div>

    <div class="tarjeta">
        <div class="overflow-x-auto">
            <table v-if="documentos.data.length" class="tabla">
                <thead><tr><th>Recepción</th><th>Proveedor</th><th>Documento</th><th class="text-right">Total</th><th>{{ vista === 'en_plazo' ? 'Plazo' : 'Respuesta' }}</th><th class="w-px"></th></tr></thead>
                <tbody>
                    <tr v-for="d in documentos.data" :key="d.id">
                        <td class="num whitespace-nowrap">{{ fecha(d.fecha_recepcion) }}</td>
                        <td><div>{{ d.razon_social }}</div><div class="num text-[13px] text-grafito">{{ d.rut ? rut(d.rut) : '' }}</div></td>
                        <td class="whitespace-nowrap"><Link :href="`/documentos/compras/${d.id}`" class="font-semibold text-naranja-profundo">{{ d.tipo }} N° {{ d.folio }}</Link></td>
                        <td class="num whitespace-nowrap text-right">{{ pesos(d.monto_total) }}</td>
                        <td>
                            <template v-if="vista === 'en_plazo'">
                                <Chip chico :tono="d.dias <= 2 ? 'error' : 'alerta'">{{ d.dias === 0 ? 'Vence hoy' : `Quedan ${d.dias} días` }}</Chip>
                                <div class="num text-[13px] text-grafito">Hasta el {{ fecha(d.plazo) }}</div>
                            </template>
                            <template v-else>
                                <Chip chico :tono="d.estado_sii === 'aceptado' ? 'ok' : 'error'">{{ d.estado_sii === 'aceptado' ? 'Aceptado' : 'Reclamado' }}</Chip>
                                <div class="text-[13px] text-grafito">{{ reclamos[d.reclamo_codigo ?? ''] }} · {{ fechaHora(d.reclamo_at) }}</div>
                            </template>
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <div v-if="vista === 'en_plazo' && puede('documentos.reclamos-sii.editar')" class="flex justify-end gap-2">
                                <button class="btn btn-secundario btn-sm" @click="responder(d, 'ACD')">Aceptar</button>
                                <button class="btn btn-secundario btn-sm text-estado-error" @click="responder(d, 'RCD')">Reclamar</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else :titulo="vista === 'en_plazo' ? 'Nada por responder' : 'Sin respuestas registradas'" texto="Los documentos aparecen aquí cuando se carga el RCV con su fecha de recepción." />
        </div>
        <Paginacion :datos="documentos" nombre="documentos" />
    </div>
</template>
