{{--
    Superficie del calendario.
    Único punto que conoce el nombre de la vista de guava/calendar: si el paquete
    cambia o se sustituye, basta con ajustar este partial; el resto de la agenda
    (leyenda, menú de acciones, reglas) no depende de la librería.
--}}
@include('guava-calendar::widgets.calendar-widget')
