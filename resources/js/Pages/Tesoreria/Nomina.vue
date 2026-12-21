<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Nomina { id: number; numero: number; fecha_pago: string; glosa: string | null; total: number; estado: string; cuenta: string; creador: string | null; aprobador: string | null; creado_por_mi: boolean; asiento_id: number | null }
const props = defineProps<{
    nomina: Nomina;
    items: { id: number; rut: string | null; acreedor: string | null; monto: number; detalle: string; url: string }[];
    estados: Record<string, string>;
    umbral: number;
}>();
const puede = usePermisos();
const page = usePage();
const errores = computed(() => Object.values(page.props.errors ?? {}) as string[]);
const tono: Record<string, 'alerta' | 'info' | 'ok' | 'neutro'> = { borrador: 'alerta', aprobada: 'info', pagada: 'ok', anulada: 'neutro' };
const hoy = new Date().toISOString().slice(0, 10);
const base = `/tesoreria/nominas/${props.nomina.id}`;
const necesitaOtro = props.nomina.total > props.umbral;

const aprobar = () => router.post(`${base}/aprobar`, {}, { preserveScroll: true });
const pagando = ref(false);
const fechaPago = ref(props.nomina.fecha_pago <= hoy ? props.nomina.fecha_pago : hoy);
const pagar = () => router.post(`${base}/pagar`, { fecha: fechaPago.value }, { preserveScroll: true, onSuccess: () => (pagando.value = false) });
const anulando = ref(false);
const anular = () => router.post(`${base}/anular`, {}, { preserveScroll: true, onSuccess: () => (anulando.value = false) });
</script>

<template>
    <Head :title="`Nómina N° ${nomina.numero}`" />
    <Encabezado :titulo="`Nómina de pago N° ${nomina.numero}`" :bajada="`${nomina.cuenta} · pago el ${fecha(nomina.fecha_pago)}${nomina.glosa ? ' · ' + nomina.glosa : ''}`">
        <a v-if="['aprobada', 'pagada'].includes(nomina.estado) && puede('tesoreria.nominas-de-pago.exportar')" :href="`${base}/archivo`" class="btn btn-secundario"><Icono nombre="descargar" :tamano="18" /> Archivo para el banco</a>
        <button v-if="nomina.estado === 'borrador' && puede('tesoreria.nominas-de-pago.aprobar') && !(necesitaOtro && nomina.creado_por_mi)" class="btn btn-primario" @click="aprobar">Aprobar</button>
        <button v-if="nomina.estado === 'aprobada' && puede('tesoreria.nominas-de-pago.editar')" class="btn btn-primario" @click="pagando = true">Marcar pagada</button>
        <button v-if="['borrador', 'aprobada'].includes(nomina.estado) && puede('tesoreria.nominas-de-pago.eliminar')" class="btn btn-secundario" @click="anulando = true">Anular</button>
    </Encabezado>

    <div class="mb-6 flex flex-wrap items-center gap-3 text-[15px]">
        <Chip :tono="tono[nomina.estado]">{{ estados[nomina.estado] }}</Chip>
        <span class="text-grafito">Armó {{ nomina.creador }}<template v-if="nomina.aprobador"> · aprobó {{ nomina.aprobador }}</template></span>
        <span v-if="nomina.estado === 'borrador' && necesitaOtro && nomina.creado_por_mi" class="text-grafito">Supera {{ pesos(umbral) }}: la aprueba otra persona.</span>
        <Link v-if="nomina.asiento_id" :href="`/finanzas/asientos/${nomina.asiento_id}`" class="font-semibold text-naranja-profundo">Ver asiento de pago</Link>
    </div>

    <p v-for="e in errores" :key="e" class="mb-4 rounded-md bg-estado-error-bg px-4 py-3 text-[15px] text-estado-error">{{ e }}</p>

    <div class="tarjeta overflow-x-auto">
        <table class="tabla">
            <thead><tr><th>Beneficiario</th><th>Documento</th><th class="text-right">Monto</th></tr></thead>
            <tbody>
                <tr v-for="i in items" :key="i.id">
                    <td><div>{{ i.acreedor }}</div><div v-if="i.rut" class="num text-[13px] text-grafito">{{ rut(i.rut) }}</div></td>
                    <td><Link :href="i.url" class="text-naranja-profundo">{{ i.detalle }}</Link></td>
                    <td class="num text-right">{{ pesos(i.monto) }}</td>
                </tr>
            </tbody>
            <tfoot><tr><td colspan="2" class="font-semibold">Total</td><td class="num text-right font-semibold">{{ pesos(nomina.total) }}</td></tr></tfoot>
        </table>
    </div>

    <Modal :abierto="pagando" titulo="Marcar nómina pagada" @cerrar="pagando = false">
        <p class="mb-4 text-[15px] text-grafito">Hazlo cuando el banco ejecute las transferencias. Se registra el asiento: proveedores y honorarios por pagar contra la cuenta bancaria, y los documentos quedan pagados.</p>
        <Campo etiqueta="Fecha en que pagó el banco" id="fecha-pagada" obligatorio><input id="fecha-pagada" v-model="fechaPago" type="date" :max="hoy" class="campo h-11" /></Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="pagando = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="!fechaPago" @click="pagar">Marcar pagada</button>
        </template>
    </Modal>

    <Modal :abierto="anulando" :titulo="`Anular nómina N° ${nomina.numero}`" @cerrar="anulando = false">
        <p class="text-[15px] text-grafito">Los documentos vuelven a quedar pendientes de pago y se pueden incluir en otra nómina.</p>
        <template #pie>
            <button class="btn btn-secundario" @click="anulando = false">Cancelar</button>
            <button class="btn btn-primario" @click="anular">Anular</button>
        </template>
    </Modal>
</template>
