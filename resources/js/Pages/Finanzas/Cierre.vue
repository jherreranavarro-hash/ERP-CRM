<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import { fechaHora, pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Verificacion { clave: string; bien?: string; titulo: string; cantidad: number; bloquea: boolean; url: string | null; ayuda: string }
interface Centralizacion { iva_debito: number; iva_credito: number; remanente_anterior: number; iva_a_pagar: number; remanente_siguiente: number; retencion_honorarios: number; ppm: number; total: number }
const props = defineProps<{
    periodo: string;
    cerrado: boolean;
    cierre_hasta: string | null;
    inicio: string | null;
    saldo_inicial: { monto: number; vigente: number | null } | null;
    verificaciones: Verificacion[];
    centralizacion: Centralizacion;
    cierre: {
        centralizado_por: string | null; centralizado_at: string | null; centralizado_por_mi: boolean; asiento_id: number | null; centralizacion: Centralizacion | null;
        cerrado_por: string | null; cerrado_at: string | null; reabierto_por: string | null; reabierto_at: string | null; motivo_reapertura: string | null;
    } | null;
    historial: { periodo: string; estado: string; cerrado_por: string | null; cerrado_at: string | null; reabierto: boolean }[];
}>();
const puede = usePermisos();
const page = usePage();
const errores = computed(() => Object.values(page.props.errors ?? {}) as string[]);

const mes = ref(props.periodo);
const ir = () => router.get('/finanzas/cierre-mensual', { periodo: mes.value }, { replace: true });
const bloqueos = computed(() => props.verificaciones.filter((v) => v.bloquea && v.cantidad > 0));
const soloCentralizacion = computed(() => bloqueos.value.length === 1 && bloqueos.value[0].clave === 'centralizacion');
const nombreMes = computed(() => { const t = new Date(`${props.periodo}-15T12:00:00`).toLocaleDateString('es-CL', { month: 'long', year: 'numeric' }); return t.charAt(0).toUpperCase() + t.slice(1); });

const post = (accion: string, datos: Record<string, string> = {}) => router.post(`/finanzas/cierre-mensual/${accion}`, { periodo: props.periodo, ...datos }, { preserveScroll: true });
const reabriendo = ref(false);
const motivo = ref('');
const reabrir = () => router.post('/finanzas/cierre-mensual/reabrir', { periodo: props.periodo, motivo: motivo.value }, { preserveScroll: true, onSuccess: () => { reabriendo.value = false; motivo.value = ''; } });
// Verificaciones de sí o no: no muestran cantidad.
const sinNumero = ['anterior', 'centralizacion', 'f29', 'saldo_inicial'];
const antesDelInicio = computed(() => !!props.inicio && props.periodo < props.inicio.slice(0, 7));
const ultimoCerrado = computed(() => props.cerrado && props.cierre_hasta?.startsWith(props.periodo));

const lineas = computed(() => {
    const c = props.centralizacion;
    return [
        ['IVA débito del mes', c.iva_debito], ['IVA crédito del mes', -c.iva_credito], ['Remanente del mes anterior', -c.remanente_anterior],
        ['IVA a pagar', c.iva_a_pagar], ['Remanente para el mes siguiente', c.remanente_siguiente], ['Retención de honorarios', c.retencion_honorarios], ['PPM (del F29 guardado)', c.ppm],
    ] as [string, number][];
});
</script>

<template>
    <Head title="Cierre mensual" />
    <Encabezado titulo="Cierre mensual" :bajada="cierre_hasta ? `Contabilidad cerrada hasta el ${cierre_hasta.split('-').reverse().join('-')}.` : 'Aún no se ha cerrado ningún mes.'">
        <input v-model="mes" type="month" class="campo h-11 w-44" aria-label="Período" @change="ir" />
    </Encabezado>

    <p v-for="e in errores" :key="e" class="mb-4 rounded-md bg-estado-error-bg px-4 py-3 text-[15px] text-estado-error">{{ e }}</p>

    <div class="mb-6 flex flex-wrap items-center gap-3">
        <h2 class="titulo-ancho text-[20px] font-bold">{{ nombreMes }}</h2>
        <Chip :tono="antesDelInicio ? 'neutro' : cerrado ? 'ok' : bloqueos.length ? 'alerta' : 'info'">{{ antesDelInicio ? 'Antes del inicio' : cerrado ? 'Cerrado' : bloqueos.length ? 'Con pendientes' : 'Listo para cerrar' }}</Chip>
        <span v-if="cierre?.cerrado_por && cerrado" class="text-[14px] text-grafito">Cerró {{ cierre.cerrado_por }} el {{ fechaHora(cierre.cerrado_at) }}</span>
        <span v-if="cierre?.reabierto_por && !cerrado" class="text-[14px] text-grafito">Reabierto por {{ cierre.reabierto_por }}: {{ cierre.motivo_reapertura }}</span>
        <div class="ml-auto flex gap-2">
            <button v-if="!cerrado && puede('finanzas.cierre-mensual.editar')" class="btn btn-secundario" @click="post('centralizar')">{{ cierre?.centralizado_at ? 'Recalcular centralización' : 'Centralizar impuestos' }}</button>
            <button v-if="!cerrado && puede('finanzas.cierre-mensual.aprobar')" class="btn btn-primario" :disabled="bloqueos.length > 0 || cierre?.centralizado_por_mi" :title="cierre?.centralizado_por_mi ? 'Quien centraliza no cierra' : ''" @click="post('cerrar')">Cerrar el mes</button>
            <button v-if="ultimoCerrado && puede('finanzas.cierre-mensual.aprobar')" class="btn btn-secundario" @click="reabriendo = true">Reabrir</button>
        </div>
    </div>

    <p v-if="antesDelInicio" class="mb-6 rounded-md bg-estado-info-bg px-4 py-3 text-[15px] text-estado-info">
        Este mes es anterior al inicio de la contabilidad en este sistema ({{ inicio?.split('-').reverse().join('-') }}): se lleva en los libros anteriores y aquí no se cierra.
    </p>

    <div v-if="saldo_inicial && !cerrado" class="tarjeta mb-6 flex flex-wrap items-center gap-4 p-4">
        <div class="flex-1">
            <div class="font-semibold">Saldo inicial de proveedores: <span class="num">{{ pesos(saldo_inicial.monto) }}</span></div>
            <div class="text-[14px] text-grafito">
                Deuda por documentos recibidos antes del {{ inicio?.split('-').reverse().join('-') }}: entra como apertura (Proveedores contra Saldos de apertura por conciliar) y esos documentos se pagan sin imputarlos.
                <template v-if="saldo_inicial.vigente !== null"> Contabilizado: {{ pesos(saldo_inicial.vigente) }}.</template>
            </div>
        </div>
        <button v-if="puede('finanzas.cierre-mensual.editar') && saldo_inicial.vigente !== saldo_inicial.monto" class="btn btn-secundario" @click="post('saldo-inicial')">{{ saldo_inicial.vigente === null ? 'Cargar saldo inicial' : 'Actualizar saldo inicial' }}</button>
    </div>

    <div v-if="!antesDelInicio" class="grid gap-6 lg:grid-cols-3">
        <div class="tarjeta lg:col-span-2">
            <h3 class="border-b border-linea px-4 py-3 font-semibold">Verificaciones</h3>
            <ul>
                <li v-for="v in verificaciones" :key="v.clave" class="flex items-start gap-3 border-b border-linea px-4 py-3 last:border-0">
                    <Chip chico :tono="v.cantidad === 0 ? 'ok' : v.bloquea ? 'error' : 'alerta'">{{ v.cantidad === 0 ? 'Bien' : v.bloquea ? 'Bloquea' : 'Revisar' }}</Chip>
                    <div class="flex-1">
                        <div class="font-semibold">{{ v.cantidad === 0 ? (v.bien ?? v.titulo) : v.titulo }}<span v-if="v.cantidad > 0 && !sinNumero.includes(v.clave)" class="num">: {{ v.cantidad }}</span></div>
                        <div v-if="v.cantidad > 0" class="text-[14px] text-grafito">{{ v.ayuda }}</div>
                    </div>
                    <Link v-if="v.url && v.cantidad > 0" :href="v.url" class="text-[14px] font-semibold text-naranja-profundo">Revisar</Link>
                </li>
            </ul>
            <p v-if="soloCentralizacion && !cerrado" class="border-t border-linea px-4 py-3 text-[14px] text-grafito">Solo falta centralizar. Después, otra persona con permiso de cierre cierra el mes.</p>
        </div>

        <div class="tarjeta p-4">
            <h3 class="mb-3 font-semibold">Centralización de impuestos</h3>
            <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 text-[15px]">
                <template v-for="[n, m] in lineas" :key="n"><dt class="text-grafito">{{ n }}</dt><dd class="num text-right">{{ pesos(m) }}</dd></template>
                <dt class="mt-2 border-t border-linea pt-2 font-semibold">Impuestos por pagar</dt><dd class="num mt-2 border-t border-linea pt-2 text-right font-semibold">{{ pesos(centralizacion.total) }}</dd>
            </dl>
            <p class="mt-3 text-[13px] text-grafito">Calculado desde los asientos del mes. El IVA débito viene de las ventas contabilizadas; si se declaran ventas que no están en este sistema, el F29 no coincidirá.</p>
            <p v-if="cierre?.centralizado_at" class="mt-3 text-[14px]">
                Centralizó {{ cierre.centralizado_por }} el {{ fechaHora(cierre.centralizado_at) }}.
                <Link v-if="cierre.asiento_id" :href="`/finanzas/asientos/${cierre.asiento_id}`" class="font-semibold text-naranja-profundo">Ver asiento</Link>
            </p>
        </div>
    </div>

    <div v-if="historial.length" class="tarjeta mt-6 overflow-x-auto">
        <table class="tabla">
            <thead><tr><th>Período</th><th>Estado</th><th>Cerró</th><th>Fecha</th></tr></thead>
            <tbody>
                <tr v-for="h in historial" :key="h.periodo">
                    <td><Link :href="`/finanzas/cierre-mensual?periodo=${h.periodo}`" class="num font-semibold text-naranja-profundo">{{ h.periodo }}</Link></td>
                    <td><Chip chico :tono="h.estado === 'cerrado' ? 'ok' : 'neutro'">{{ h.estado === 'cerrado' ? 'Cerrado' : h.reabierto ? 'Reabierto' : 'Abierto' }}</Chip></td>
                    <td>{{ h.cerrado_por }}</td>
                    <td class="num">{{ fechaHora(h.cerrado_at) }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <Modal :abierto="reabriendo" :titulo="`Reabrir ${periodo}`" @cerrar="reabriendo = false">
        <Campo etiqueta="Motivo" id="motivo-reapertura" obligatorio ayuda="Queda en la auditoría. Al volver a cerrarlo se repiten las verificaciones."><textarea id="motivo-reapertura" v-model="motivo" class="campo min-h-24" maxlength="200"></textarea></Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="reabriendo = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="!motivo.trim()" @click="reabrir">Reabrir</button>
        </template>
    </Modal>
</template>
