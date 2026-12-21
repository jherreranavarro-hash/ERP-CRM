<script setup lang="ts">
import { ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { http } from '@/lib/http';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Kpi from '@/Components/Kpi.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, numero, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Fila {
    id: number; tipo: string; numero_contrato: string; descripcion: string | null; acreedor: string | null; rut: string | null; centro: string | null;
    monto_capital: number; tasa_mensual: number; cuotas: number; cuota_fija: number; saldo_capital: number; proximo_vencimiento: string | null; estado: string;
}
interface Cuota { numero: number; vencimiento: string; capital: number; interes: number; iva: number; total: number; saldo: number }
const props = defineProps<{
    obligaciones: Fila[];
    resumen: { saldo: number; vence_30: number; por_aprobar: number };
    filtros: { estado?: string };
    tipos: Record<string, string>;
    estados: Record<string, string>;
    acreedores: { id: number; rut: string; razon_social: string; tipo: string }[];
    centros: { id: number; codigo: string; nombre: string }[];
}>();
const puede = usePermisos();
const estado = ref(props.filtros.estado ?? '');
watch(estado, (e) => router.get('/acreedores/obligaciones', e ? { estado: e } : {}, { preserveState: true, replace: true }));

const hoy = new Date().toISOString().slice(0, 10);
const abierto = ref(false);
const form = useForm({
    tipo: 'prestamo', tercero_id: null as number | null, numero_contrato: '', descripcion: '', monto_capital: null as number | null,
    tasa_mensual: 1, cuotas: 12, fecha_desembolso: hoy, primera_cuota: '', centro_costo_id: props.centros[0]?.id ?? null,
});
const tabla = ref<Cuota[]>([]);
let t: ReturnType<typeof setTimeout>;
watch(() => [form.tipo, form.monto_capital, form.tasa_mensual, form.cuotas, form.primera_cuota], () => {
    clearTimeout(t);
    t = setTimeout(async () => {
        if (!form.monto_capital || !form.cuotas || !form.primera_cuota) return (tabla.value = []);
        try {
            const { data } = await http.post('/acreedores/obligaciones/simular', { tipo: form.tipo, monto_capital: form.monto_capital, tasa_mensual: form.tasa_mensual, cuotas: form.cuotas, primera_cuota: form.primera_cuota });
            tabla.value = data;
        } catch { tabla.value = []; }
    }, 300);
});
const guardar = () => form.post('/acreedores/obligaciones');
const tono: Record<string, 'alerta' | 'info' | 'ok' | 'neutro'> = { borrador: 'alerta', vigente: 'info', pagada: 'ok', anulada: 'neutro' };
</script>

<template>
    <Head title="Préstamos y leasing" />
    <Encabezado titulo="Préstamos y leasing" bajada="Créditos bancarios y contratos de leasing con su tabla de cuotas. Otra persona aprueba el alta; cada cuota pagada se contabiliza con su interés al centro de costo.">
        <button v-if="puede('acreedores.obligaciones.crear')" class="btn btn-primario" @click="abierto = true"><Icono nombre="mas" :tamano="18" /> Nueva obligación</button>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Capital adeudado" :valor="pesos(resumen.saldo)" tono="naranja" />
        <Kpi etiqueta="Cuotas que vencen en 30 días" :valor="pesos(resumen.vence_30)" />
        <Kpi etiqueta="Por aprobar" :valor="numero(resumen.por_aprobar)" />
    </div>

    <div class="tarjeta">
        <div class="border-b border-linea p-4">
            <select v-model="estado" class="campo h-11 w-auto" aria-label="Estado"><option value="">Todos los estados</option><option v-for="(n, k) in estados" :key="k" :value="k">{{ n }}</option></select>
        </div>
        <div class="overflow-x-auto">
            <table v-if="obligaciones.length" class="tabla">
                <thead><tr><th>Contrato</th><th>Acreedor</th><th class="text-right">Capital</th><th class="text-right">Cuota</th><th class="text-right">Saldo</th><th>Próximo vencimiento</th><th>Estado</th></tr></thead>
                <tbody>
                    <tr v-for="o in obligaciones" :key="o.id">
                        <td><Link :href="`/acreedores/obligaciones/${o.id}`" class="font-semibold text-naranja-profundo">{{ tipos[o.tipo] }} {{ o.numero_contrato }}</Link><div v-if="o.descripcion" class="text-[13px] text-grafito">{{ o.descripcion }}</div></td>
                        <td><div>{{ o.acreedor }}</div><div class="num text-[13px] text-grafito">{{ o.rut ? rut(o.rut) : '' }}</div></td>
                        <td class="num text-right">{{ pesos(o.monto_capital) }}<div class="text-[13px] text-grafito">{{ o.cuotas }} cuotas · {{ o.tasa_mensual }} % mensual</div></td>
                        <td class="num text-right">{{ pesos(o.cuota_fija) }}</td>
                        <td class="num text-right font-semibold">{{ pesos(o.saldo_capital) }}</td>
                        <td class="num">{{ o.proximo_vencimiento ? fecha(o.proximo_vencimiento) : '—' }}</td>
                        <td><Chip chico :tono="tono[o.estado]">{{ estados[o.estado] }}</Chip></td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else titulo="Sin préstamos ni leasing" texto="Registra el primero con su tasa y número de cuotas." />
        </div>
    </div>

    <Modal :abierto="abierto" titulo="Nueva obligación" ancho="lg" @cerrar="abierto = false">
        <form id="form-obligacion" class="grid gap-5 sm:grid-cols-2" @submit.prevent="guardar">
            <Campo etiqueta="Tipo" id="tipo" :error="form.errors.tipo" obligatorio>
                <select id="tipo" v-model="form.tipo" class="campo h-11"><option v-for="(n, k) in tipos" :key="k" :value="k">{{ n }}</option></select>
            </Campo>
            <Campo etiqueta="Acreedor" id="tercero" :error="form.errors.tercero_id" obligatorio ayuda="Banco o empresa de leasing, desde Proveedores y acreedores.">
                <select id="tercero" v-model="form.tercero_id" class="campo h-11"><option :value="null">Elige</option><option v-for="a in acreedores" :key="a.id" :value="a.id">{{ a.razon_social }} · {{ rut(a.rut) }}</option></select>
            </Campo>
            <Campo etiqueta="N° de contrato u operación" id="contrato" :error="form.errors.numero_contrato" obligatorio><input id="contrato" v-model="form.numero_contrato" class="campo h-11" maxlength="40" /></Campo>
            <Campo etiqueta="Descripción" id="descripcion" :error="form.errors.descripcion"><input id="descripcion" v-model="form.descripcion" class="campo h-11" maxlength="200" /></Campo>
            <Campo etiqueta="Capital" id="capital" :error="form.errors.monto_capital" obligatorio><input id="capital" v-model.number="form.monto_capital" type="number" min="1" class="campo num h-11" /></Campo>
            <Campo etiqueta="Tasa de interés mensual (%)" id="tasa" :error="form.errors.tasa_mensual" obligatorio><input id="tasa" v-model.number="form.tasa_mensual" type="number" min="0" max="10" step="0.001" class="campo num h-11" /></Campo>
            <Campo etiqueta="Número de cuotas" id="cuotas" :error="form.errors.cuotas" obligatorio><input id="cuotas" v-model.number="form.cuotas" type="number" min="1" max="360" class="campo num h-11" /></Campo>
            <Campo etiqueta="Centro de costo de los intereses" id="centro" :error="form.errors.centro_costo_id" obligatorio>
                <select id="centro" v-model="form.centro_costo_id" class="campo h-11"><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Fecha de desembolso o firma" id="desembolso" :error="form.errors.fecha_desembolso" obligatorio><input id="desembolso" v-model="form.fecha_desembolso" type="date" class="campo h-11" /></Campo>
            <Campo etiqueta="Vencimiento de la primera cuota" id="primera" :error="form.errors.primera_cuota" obligatorio><input id="primera" v-model="form.primera_cuota" type="date" class="campo h-11" /></Campo>
        </form>
        <div v-if="tabla.length" class="mt-6">
            <p class="mb-2 text-[14px] text-grafito">Cuota fija de {{ pesos(tabla[0].capital + tabla[0].interes) }}{{ form.tipo === 'leasing' ? ' más IVA' : '' }}. Intereses totales {{ pesos(tabla.reduce((s, c) => s + c.interes, 0)) }}.</p>
            <div class="max-h-64 overflow-y-auto rounded border border-linea">
                <table class="tabla">
                    <thead><tr><th>N°</th><th>Vence</th><th class="text-right">Capital</th><th class="text-right">Interés</th><th v-if="form.tipo === 'leasing'" class="text-right">IVA</th><th class="text-right">Total</th><th class="text-right">Saldo</th></tr></thead>
                    <tbody><tr v-for="c in tabla" :key="c.numero"><td class="num">{{ c.numero }}</td><td class="num">{{ fecha(c.vencimiento) }}</td><td class="num text-right">{{ pesos(c.capital) }}</td><td class="num text-right">{{ pesos(c.interes) }}</td><td v-if="form.tipo === 'leasing'" class="num text-right">{{ pesos(c.iva) }}</td><td class="num text-right">{{ pesos(c.total) }}</td><td class="num text-right">{{ pesos(c.saldo) }}</td></tr></tbody>
                </table>
            </div>
        </div>
        <template #pie>
            <button class="btn btn-secundario" @click="abierto = false">Cancelar</button>
            <button type="submit" form="form-obligacion" class="btn btn-primario" :disabled="form.processing">Registrar</button>
        </template>
    </Modal>
</template>
