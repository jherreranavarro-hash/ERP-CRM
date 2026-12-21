<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import { fecha, fechaHora, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Cuota { id: number; numero: number; vencimiento: string; capital: number; interes: number; iva: number; total: number; saldo: number; estado: string; pagada_el: string | null; asiento_id: number | null }
const props = defineProps<{
    obligacion: {
        id: number; tipo: string; numero_contrato: string; descripcion: string | null; acreedor: string | null; rut: string | null; centro: string | null;
        monto_capital: number; tasa_mensual: number; cuotas: number; cuota_fija: number; afecta_iva: boolean; fecha_desembolso: string; estado: string;
        creador: string | null; aprobador: string | null; aprobado_at: string | null; creado_por_mi: boolean; asiento_id: number | null;
    };
    cuotas: Cuota[];
    estados: Record<string, string>;
    tipos: Record<string, string>;
}>();
const puede = usePermisos();
const o = computed(() => props.obligacion);
const siguiente = computed(() => props.cuotas.find((c) => c.estado === 'pendiente'));
const ultimaPagada = computed(() => [...props.cuotas].reverse().find((c) => c.estado === 'pagada'));
const pagado = computed(() => props.cuotas.filter((c) => c.estado === 'pagada').reduce((s, c) => s + c.total, 0));
const saldo = computed(() => props.cuotas.filter((c) => c.estado === 'pendiente').reduce((s, c) => s + c.capital, 0));

const hoy = new Date().toISOString().slice(0, 10);
const pagando = ref<Cuota | null>(null);
const fechaPago = ref(hoy);
const reversando = ref<Cuota | null>(null);
const motivo = ref('');
const post = (url: string, datos: Record<string, string> = {}) => router.post(url, datos, { preserveScroll: true, onSuccess: () => { pagando.value = null; reversando.value = null; motivo.value = ''; } });
const tono: Record<string, 'alerta' | 'info' | 'ok' | 'neutro'> = { borrador: 'alerta', vigente: 'info', pagada: 'ok', anulada: 'neutro' };
</script>

<template>
    <Head :title="`${tipos[o.tipo]} ${o.numero_contrato}`" />
    <Encabezado :titulo="`${tipos[o.tipo]} ${o.numero_contrato}`" :bajada="`${o.acreedor ?? ''} · ${o.rut ? rut(o.rut) : ''}`" volver="/acreedores/obligaciones">
        <template v-if="o.estado === 'borrador'">
            <button v-if="puede('acreedores.obligaciones.eliminar')" class="btn btn-secundario" @click="post(`/acreedores/obligaciones/${o.id}/anular`)">Anular</button>
            <button v-if="puede('acreedores.obligaciones.aprobar')" class="btn btn-primario" :disabled="o.creado_por_mi" :title="o.creado_por_mi ? 'Quien registra no aprueba: debe hacerlo otra persona.' : ''" @click="post(`/acreedores/obligaciones/${o.id}/aprobar`)">Aprobar y contabilizar</button>
        </template>
    </Encabezado>

    <section class="tarjeta mb-6 p-5">
        <dl class="grid gap-4 sm:grid-cols-4">
            <div><dt class="etiqueta">Estado</dt><dd><Chip :tono="tono[o.estado]">{{ estados[o.estado] }}</Chip></dd></div>
            <div><dt class="etiqueta">Capital</dt><dd class="num font-semibold">{{ pesos(o.monto_capital) }}</dd></div>
            <div><dt class="etiqueta">Tasa mensual</dt><dd class="num">{{ o.tasa_mensual }} %</dd></div>
            <div><dt class="etiqueta">Cuota fija</dt><dd class="num">{{ pesos(o.cuota_fija) }}{{ o.afecta_iva ? ' + IVA' : '' }}</dd></div>
            <div><dt class="etiqueta">Desembolso</dt><dd class="num">{{ fecha(o.fecha_desembolso) }}</dd></div>
            <div><dt class="etiqueta">Pagado</dt><dd class="num">{{ pesos(pagado) }}</dd></div>
            <div><dt class="etiqueta">Capital adeudado</dt><dd class="num font-semibold">{{ pesos(saldo) }}</dd></div>
            <div><dt class="etiqueta">Intereses a</dt><dd>{{ o.centro }}</dd></div>
        </dl>
        <p class="mt-4 text-[14px] text-grafito">
            Registró {{ o.creador }}.<span v-if="o.aprobador"> Aprobó {{ o.aprobador }} el {{ fechaHora(o.aprobado_at) }}.</span>
            <Link v-if="o.asiento_id" :href="`/finanzas/asientos/${o.asiento_id}`" class="font-semibold text-naranja-profundo">Ver asiento del alta</Link>
        </p>
        <p v-if="o.descripcion" class="mt-1 text-[14px]">{{ o.descripcion }}</p>
    </section>

    <div class="tarjeta overflow-x-auto">
        <table class="tabla">
            <thead><tr><th>N°</th><th>Vence</th><th class="text-right">Capital</th><th class="text-right">Interés</th><th v-if="o.afecta_iva" class="text-right">IVA</th><th class="text-right">Total</th><th class="text-right">Saldo</th><th>Estado</th><th class="w-px"></th></tr></thead>
            <tbody>
                <tr v-for="c in cuotas" :key="c.id">
                    <td class="num">{{ c.numero }}</td>
                    <td class="num">{{ fecha(c.vencimiento) }}</td>
                    <td class="num text-right">{{ pesos(c.capital) }}</td>
                    <td class="num text-right">{{ pesos(c.interes) }}</td>
                    <td v-if="o.afecta_iva" class="num text-right">{{ pesos(c.iva) }}</td>
                    <td class="num text-right font-semibold">{{ pesos(c.total) }}</td>
                    <td class="num text-right">{{ pesos(c.saldo) }}</td>
                    <td>
                        <Chip v-if="c.estado === 'pagada'" chico tono="ok">Pagada {{ fecha(c.pagada_el) }}</Chip>
                        <Chip v-else-if="c.vencimiento < hoy" chico tono="error">Vencida</Chip>
                        <Chip v-else chico>Pendiente</Chip>
                    </td>
                    <td class="whitespace-nowrap text-right">
                        <button v-if="o.estado === 'vigente' && c.id === siguiente?.id && puede('acreedores.obligaciones.editar')" class="btn btn-primario btn-sm" @click="pagando = c; fechaPago = hoy">Registrar pago</button>
                        <button v-if="c.id === ultimaPagada?.id && puede('acreedores.obligaciones.eliminar')" class="btn btn-secundario btn-sm" @click="reversando = c">Reversar</button>
                        <Link v-if="c.asiento_id" :href="`/finanzas/asientos/${c.asiento_id}`" class="btn btn-secundario btn-sm ml-2">Asiento</Link>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <Modal :abierto="pagando !== null" :titulo="`Pago de la cuota N° ${pagando?.numero}`" @cerrar="pagando = null">
        <p class="mb-4 text-[15px]">Se registra el pago de {{ pesos(pagando?.total) }} desde Banco: {{ pesos(pagando?.capital) }} de capital, {{ pesos(pagando?.interes) }} de interés<span v-if="pagando?.iva"> y {{ pesos(pagando?.iva) }} de IVA</span>.</p>
        <Campo etiqueta="Fecha del pago" id="fecha-pago" obligatorio><input id="fecha-pago" v-model="fechaPago" type="date" :max="hoy" class="campo h-11" /></Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="pagando = null">Cancelar</button>
            <button class="btn btn-primario" :disabled="!fechaPago" @click="post(`/acreedores/cuotas/${pagando!.id}/pagar`, { fecha: fechaPago })">Registrar pago</button>
        </template>
    </Modal>

    <Modal :abierto="reversando !== null" :titulo="`Reversar el pago de la cuota N° ${reversando?.numero}`" @cerrar="reversando = null">
        <Campo etiqueta="Motivo" id="motivo" obligatorio ayuda="Se registra un asiento de reverso y la cuota vuelve a quedar pendiente."><textarea id="motivo" v-model="motivo" class="campo min-h-24" maxlength="200"></textarea></Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="reversando = null">Cancelar</button>
            <button class="btn btn-primario" :disabled="!motivo.trim()" @click="post(`/acreedores/cuotas/${reversando!.id}/reversar`, { motivo })">Reversar</button>
        </template>
    </Modal>
</template>
