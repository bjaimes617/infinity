<script src="{{asset('plugins/sweetalert2/sweetalert2.min.js')}}" type="text/javascript"></script>
<script src="{{asset('plugins/toastr/toastr.min.js')}}" type="text/javascript"></script>
<script>
function main() {
    return Toast = Swal.mixin({
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        //confirmButtonText :'<i class="fas fa-check-circle"></i>',
        timer: 10000,           
        timerProgressBar: true,
        didOpen: (toast) => {
            toast.onmouseenter = Swal.stopTimer;
            toast.onmouseleave = Swal.resumeTimer;
        }
    });
};
</script>

@if(Session('success'))
<script>
    $(function () {
        var Toastr = main();
        Toastr.fire({
            icon: 'success',
            title: "&nbsp;" + $('<div>').text(@json(Session::get('success'))).html(),
        });
    });
</script>
@endif
@if(Session('error'))
<script>
    $(function () {
        var Toastr = main();
        Toastr.fire({
            icon: 'error',
            title: "&nbsp; " + $('<div>').text(@json(Session::get('error'))).html(),
        });
    });
</script>
@endif
@if(Session('info'))
<script>
    $(function () {
        var Toastr = main();
        Toastr.fire({
            icon: 'info',
            title: "&nbsp; " + $('<div>').text(@json(Session::get('info'))).html(),
        });
    });
</script>
@endif
@if(Session('warning'))
<script>
    $(function () {
        var Toastr = main();
        Toastr.fire({
            icon: 'warning',
            title: "&nbsp; " + $('<div>').text(@json(Session::get('warning'))).html(),
        });
    });
</script>
@endif
@if(Session('question'))
<script>
    $(function () {
        var Toastr = main();
        Toastr.fire({
            icon: 'question',
            title: "&nbsp; " + $('<div>').text(@json(Session::get('question'))).html(),
        });
    });
</script>
@endif

@if(Session('errorimports'))
<script>
    $(function () {
        var importErrors = @json(array_values((array) Session::get('errorimports')));
        var msg = importErrors.map(function (error) {
            return "&nbsp; " + $('<div>').text(String(error)).html() + " <br />";
        }).join("");
        var Toastr = main();
        Toastr.fire({
            icon: 'error',
            title: msg,
        });
    });
</script>
@endif

@if(count($errors) > 0)
<script>
    $(function () {
        var validationErrors = @json($errors->all());
        var msg = validationErrors.map(function (error) {
            return "&nbsp; " + $('<div>').text(String(error)).html() + " <br />";
        }).join("");
        var Toastr = main();
        Toastr.fire({
            icon: 'error',
            title: msg,
        });
    });
</script>
@endif