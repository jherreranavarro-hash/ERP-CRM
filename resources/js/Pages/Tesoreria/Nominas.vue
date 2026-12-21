<script setup lang="ts">
import { reactive, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import type { Paginado } from '@/types';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Paginacion from '@/Components/Paginacion.vue';
import Vacio from '@/Components/Vacio.vue';
import { fecha, pesos } from '@/lib/formato';

interface Nomina { id: number; numero: number; fecha_pago: string; glosa: string | null; total: number; estado: string; items: number; cuenta: string | null; creador: string | null; aprobador: string | null }
const props = defineProps<{ nominas: Paginado<Nomina>; estados: Record<string, string>; filtros: { estado?: string } }>();
const f = reactive({ estado: props.filtros.estado ?? '' });
watch(f, () => router.get('/tesoreria/nominas', f.estado ? { estado: f.estado } : {}, { preserveState: true, replace: true }));
const tono: Record<string, 'alerta' | 'info' | 'ok' | 'neutro'> = { borrador: 'alerta', aprobada: 'info', pagada: 'ok', anulada: 'neutro' };
</script>

<template>
    <Head title="Nóminas de pago" />
    <Encabezado titulo="Nóminas de pago" bajada="Grupos de pagos a proveedores y prestadores que se envían juntos al banco. Se arman desde Vencimientos.">
        <Link href="/tesoreria/vencimientos" class="btn btn-primario">Ir a vencimientos</Link>
    </Encabezado>

    <div class="tarjeta">
        <div class="grid gap-3 border-b border-linea p-4 md:grid-cols-4">
            <select v-model="f.estado" class="campo h-11" aria-label="Estado"><option value="">Todos los estados</option><option v-for="(n, k) in estados" :key="k" :value="k">{{ n }}</option></select>
        </div>
        <div class="overflow-x-auto">
            <table v-if="nominas.data.length" class="tabla">
                <thead><tr><th>N°</th><th>Fecha de pago</th><th>Cuenta de cargo</th><th>Glosa</th><th class="text-right">Pagos</th><th class="text-right">Total</th><th>Armó / aprobó</th><th>Estado</th></tr></thead>
                <tbody>
                    <tr v-for="n in nominas.data" :key="n.id">
                        <td><Link :href="`/tesoreria/nominas/${n.id}`" class="num font-semibold text-naranja-profundo">N° {{ n.numero }}</Link></td>
                        <td class="num">{{ fecha(n.fecha_pago) }}</td>
                        <td class="text-[14px]">{{ n.cuenta }}</td>
                        <td class="text-[14px] text-grafito">{{ n.glosa }}</td>
                        <td class="num text-right">{{ n.items }}</td>
                        <td class="num text-right font-semibold">{{ pesos(n.total) }}</td>
                        <td class="text-[14px] text-grafito">{{ n.creador }}<template v-if="n.aprobador"> / {{ n.aprobador }}</template></td>
                        <td><Chip chico :tono="tono[n.estado]">{{ estados[n.estado] }}</Chip></td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else titulo="Sin nóminas" texto="Elige documentos en Vencimientos y arma la primera nómina." />
        </div>
        <Paginacion :datos="nominas" nombre="nóminas" />
    </div>
</template>
